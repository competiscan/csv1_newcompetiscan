<?php
require_once('includes/globalSession.php');
require_once('includes/checklogin.php');

header('Content-Type: application/json');

if (!isset($_SESSION['sess_username'])) {
    echo json_encode(['error' => 'Unauthorized']);
    exit;
}

$action   = isset($_POST['action']) ? $_POST['action'] : '';
$question = isset($_POST['question']) ? trim($_POST['question']) : '';
$ssid     = isset($_POST['ssid']) ? (int)$_POST['ssid'] : 0;
$postdata = isset($_POST['post_data']) ? $_POST['post_data'] : '{}';

/* Entry IDs selected by the user on the search results page */
$entry_ids = [];
if (!empty($_POST['entry_ids'])) {
    $raw = is_array($_POST['entry_ids']) ? $_POST['entry_ids'] : explode(',', $_POST['entry_ids']);
    foreach ($raw as $eid) {
        $entry_ids[] = htmlspecialchars(strip_tags(trim($eid)), ENT_QUOTES);
    }
}

if ($action !== 'ask_ai' || $question === '') {
    echo json_encode(['error' => 'Invalid request']);
    exit;
}

/* ---------------------------------------------------------------
 * API 2 — AI Chat
 * Endpoint  : TODO — replace with real URL once shared
 * Request   : POST JSON  { "question": "...", "entry_ids": [...],
 *                          "user_id": N, "ssid": N }
 * Response  : { "answer": "..." }  OR  { "response": "..." }
 * --------------------------------------------------------------- */
$payload             = json_decode($postdata, true) ?: [];
$payload['question'] = $question;
$payload['user_id']  = (int)$_SESSION['sess_userID'];
$payload['ssid']     = $ssid;
if (!empty($entry_ids)) {
    $payload['entry_ids'] = $entry_ids;
}

$AI_CHAT_URL = 'https://api1-uat.competiscan.com/ai-powersearch-uat/v1/ai_chat';

$ch = curl_init($AI_CHAT_URL);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
curl_setopt($ch, CURLOPT_POST, 1);
curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
curl_setopt($ch, CURLOPT_TIMEOUT, 60);
$response = curl_exec($ch);

if (curl_error($ch)) {
    echo json_encode([
        'answer' => 'Sorry, I could not process your question at this time. Please try again later.',
        'error'  => curl_error($ch),
    ]);
    curl_close($ch);
    exit;
}
curl_close($ch);

$data = json_decode($response, true);
if ($data && isset($data['answer'])) {
    echo json_encode(['answer' => $data['answer']]);
} elseif ($data && isset($data['response'])) {
    echo json_encode(['answer' => $data['response']]);
} else {
    echo json_encode(['answer' => $response]);
}
