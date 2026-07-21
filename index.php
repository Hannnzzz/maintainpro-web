<?php
require 'vendor/autoload.php';

use Google\Auth\Credentials\ServiceAccountCredentials;

function getAccessToken() {
    $scopes = ['https://www.googleapis.com/auth/datastore'];
    $creds = new ServiceAccountCredentials($scopes, __DIR__ . '/firebase-credentials.json');
    $token = $creds->fetchAuthToken();
    return $token['access_token'];
}

function firestoreGet($collection, $projectId) {
    $token = getAccessToken();
    $url = "https://firestore.googleapis.com/v1/projects/$projectId/databases/(default)/documents/$collection";

    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ["Authorization: Bearer $token"]);
    $response = curl_exec($ch);
    curl_close($ch);
    return json_decode($response, true);
}

$projectId = 'arlegacy-maintenance';
$data = firestoreGet('tasks', $projectId);

echo "<h1>Firebase Connection Test</h1>";

if (isset($data['documents'])) {
    foreach ($data['documents'] as $doc) {
        $fields = $doc['fields'];
        $name = $fields['machine_name']['stringValue'] ?? 'Unnamed';
        echo "<p>" . htmlspecialchars($name) . "</p>";
    }
} else {
    echo "<p>No documents found.</p>";
}