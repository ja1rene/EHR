<?php
require_once __DIR__ . "/../includes/auth.php";
require_role('doctor');

header('Content-Type: application/json');

$q = trim(preg_replace('/\s+/', ' ', (string)($_GET['q'] ?? '')));

if (mb_strlen($q) < 2 || mb_strlen($q) > 60) {
    echo json_encode(["success" => true, "results" => []]);
    exit();
}

function rx_fetch(string $term): ?array {
    $url = 'https://clinicaltables.nlm.nih.gov/api/rxterms/v3/search?' . http_build_query([
        'terms'   => $term,
        'maxList' => 10,
        'ef'      => 'STRENGTHS_AND_FORMS,RXCUIS'
    ]);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 6,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_FOLLOWLOCATION => false
    ]);
    $body = curl_exec($ch);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($body === false || $http !== 200) {
        return null;
    }

    $data = json_decode($body, true);
    if (!is_array($data) || !isset($data[1]) || !is_array($data[1])) {
        return [];
    }

    $strengthLists = is_array($data[2]['STRENGTHS_AND_FORMS'] ?? null) ? $data[2]['STRENGTHS_AND_FORMS'] : [];
    $rxcuiLists    = is_array($data[2]['RXCUIS'] ?? null) ? $data[2]['RXCUIS'] : [];

    $results = [];
    foreach ($data[1] as $i => $name) {
        $cleanName = trim(preg_replace('/\s+/', ' ', (string)$name));
        if ($cleanName === '') {
            continue;
        }

        $strengths = [];
        $list = is_array($strengthLists[$i] ?? null) ? $strengthLists[$i] : [];
        foreach ($list as $j => $s) {
            $label = trim(preg_replace('/\s+/', ' ', (string)$s));
            if ($label === '') {
                continue;
            }
            $rxcui = is_array($rxcuiLists[$i] ?? null) ? (string)($rxcuiLists[$i][$j] ?? '') : '';
            $strengths[] = ["label" => $label, "rxcui" => $rxcui];
            if (count($strengths) >= 40) {
                break;
            }
        }

        $results[] = ["name" => $cleanName, "strengths" => $strengths];
    }

    return $results;
}

$cacheKey = hash('sha256', mb_strtolower($q));

$stmt = $conn->prepare(
    "SELECT result_json FROM rx_cache
     WHERE cache_key = ? AND cached_at > (NOW() - INTERVAL 30 DAY)"
);
$stmt->bind_param("s", $cacheKey);
$stmt->execute();
$cached = $stmt->get_result()->fetch_assoc();
$stmt->close();

if ($cached) {
    echo json_encode(["success" => true, "results" => json_decode($cached['result_json'], true)]);
    exit();
}

$results = rx_fetch($q);

if ($results === null) {
    echo json_encode(["success" => false, "message" => "Drug lookup is unavailable right now. You can type the medicine manually."]);
    exit();
}

if (count($results) === 0) {
    $aliases = [
        'paracetamol'    => 'acetaminophen',
        'salbutamol'     => 'albuterol',
        'adrenaline'     => 'epinephrine',
        'noradrenaline'  => 'norepinephrine',
        'frusemide'      => 'furosemide',
        'glibenclamide'  => 'glyburide',
        'lignocaine'     => 'lidocaine',
        'pethidine'      => 'meperidine',
        'rifampicin'     => 'rifampin',
        'amoxycillin'    => 'amoxicillin'
    ];
    $lower = mb_strtolower($q);
    foreach ($aliases as $local => $us) {
        if (strpos($local, $lower) === 0 || strpos($lower, $local) === 0) {
            $alt = rx_fetch($us);
            if (is_array($alt)) {
                $results = $alt;
            }
            break;
        }
    }
}

$json = json_encode($results);
$save = $conn->prepare(
    "INSERT INTO rx_cache (cache_key, result_json) VALUES (?, ?)
     ON DUPLICATE KEY UPDATE result_json = VALUES(result_json), cached_at = NOW()"
);
$save->bind_param("ss", $cacheKey, $json);
$save->execute();
$save->close();

echo json_encode(["success" => true, "results" => $results]);