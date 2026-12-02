<?php
require_once __DIR__ . "/../includes/auth.php";
require_role('doctor');

header('Content-Type: application/json');

$q = trim((string)($_GET['q'] ?? ''));

if (mb_strlen($q) < 2 || mb_strlen($q) > 60) {
    echo json_encode(["success" => true, "results" => []]);
    exit();
}

$cacheKey = hash('sha256', mb_strtolower($q));

$stmt = $conn->prepare(
    "SELECT result_json FROM icd10_cache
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

$url = 'https://clinicaltables.nlm.nih.gov/api/icd10cm/v3/search?' . http_build_query([
    'sf'      => 'code,name',
    'terms'   => $q,
    'maxList' => 10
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
    echo json_encode(["success" => false, "message" => "Diagnosis lookup is unavailable right now."]);
    exit();
}

$data = json_decode($body, true);
$rows = (is_array($data) && isset($data[3]) && is_array($data[3])) ? $data[3] : [];

$results = [];
foreach ($rows as $r) {
    if (isset($r[0], $r[1])) {
        $results[] = ["code" => (string)$r[0], "name" => (string)$r[1]];
    }
}

$json = json_encode($results);
$save = $conn->prepare(
    "INSERT INTO icd10_cache (cache_key, result_json) VALUES (?, ?)
     ON DUPLICATE KEY UPDATE result_json = VALUES(result_json), cached_at = NOW()"
);
$save->bind_param("ss", $cacheKey, $json);
$save->execute();
$save->close();

echo json_encode(["success" => true, "results" => $results]);