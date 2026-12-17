<?php $start_time = microtime(true);
require_once('includes/globalSession.php');
require_once('includes/checklogin.php');
$currenttime = time();

/*######## Start for Page permission ########*/
if (!defined('ENV')) {
    define('ENV', getenv('SERVER_NAME'));
}
if (ENV == 'localhost') {
    $siteUrl = 'http://localhost/competiscan.com/';
} elseif (ENV == 'demo.competiscan.com') {
    $siteUrl = 'http://demo.competiscan.com/';
} else {
    $siteUrl = 'https://www.competiscan.com/';
}
$page_permission = getPagePermission();
if (!empty($_SESSION['sess_search_page_permission'])) {
    $page_permission = $_SESSION['sess_search_page_permission'];
}
$redirect_page = '';
if (!empty($page_permission)) {
    if (!in_array('power_search', $page_permission) AND in_array('trend_reports', $page_permission)) {
        $redirect_page = $siteUrl . 'trend_reports.php';
    } else if (!in_array('power_search', $page_permission) AND !in_array('trend_reports', $page_permission) AND in_array('retrieval_services', $page_permission)) {
        $redirect_page = $siteUrl . 'productPickup.php';
    }
    if (!in_array('power_search', $page_permission) AND $redirect_page != '') {
        header("Location: $redirect_page");
        die;
    }
} else {
    if (!empty($_SESSION['sess_dashboard'])) {
        $redirect_page = $siteUrl . 'dashboard.php';
    } else {
        $redirect_page = $siteUrl . 'quickHelp.php';
    }
    header("Location: $redirect_page");
    die;
}
/*######## End for Page permission ########*/

$bid = -1;
$ssid = 0;
$page = 1;
$sort = '-3';
$page_no = 1;
$save_msg = '';
$displayKeywords = '';
$search_num_of_rows = 0;

if (isset($_REQUEST['bid'])) $bid = (int)$_REQUEST['bid'];
if (isset($_REQUEST['ssid'])) $ssid = (int)$_REQUEST['ssid'];
if (isset($_GET['sort'])) $sort = (int)$_GET['sort'];
if (isset($_GET['page_no']) && $_GET['page_no'] != '') $page_no = $_GET['page_no'];
if (isset($_GET['sname'])) $save_msg = "Your search has been saved as {$_GET['sname']}";

$us_ai_query = '';
if (isset($_REQUEST['us_ai_query'])) $us_ai_query = $_REQUEST['us_ai_query'];

/* ---- AI Summarise API Call ---- */
$ai_summary_data        = [];
$ai_recommendations     = [];
$ai_suggested_questions = [];
$ai_error               = '';

$posteddata = isset($_POST['save_json_query']) ? $_POST['save_json_query'] : '{}';

/* Selected entry IDs from checkbox selection on search results page */
$selected_entry_ids = [];
if (!empty($_POST['entry_ids']) && is_array($_POST['entry_ids'])) {
    foreach ($_POST['entry_ids'] as $eid) {
        $selected_entry_ids[] = htmlspecialchars(strip_tags($eid), ENT_QUOTES);
    }
}

/* ---------------------------------------------------------------
 * Parse the free-text summary string returned by the Summarise API.
 * Format per block:
 *   Entry ID: <id>
 *   Product Headline: <text>
 *   Overview: <text>
 *   - bullet one
 *   - bullet two
 * --------------------------------------------------------------- */
function parseSummaryText(string $text): array {
    $entries = [];
    $blocks  = preg_split('/(?=^Entry ID:)/mi', trim($text));
    foreach ($blocks as $block) {
        $block = trim($block);
        if ($block === '') continue;
        $lines = explode("\n", $block);
        $entry = ['entry_id' => '', 'product_headline' => '', 'overview' => '', 'bullet_points' => [], 'image_url' => ''];
        $mode  = '';
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') continue;
            if (preg_match('/^Entry ID:\s*(.+)$/i', $line, $m)) {
                $entry['entry_id'] = trim($m[1]);
                $mode = '';
            } elseif (preg_match('/^Product Headline:\s*(.*)$/i', $line, $m)) {
                $entry['product_headline'] = trim($m[1]);
                $mode = 'headline';
            } elseif (preg_match('/^Overview:\s*(.*)$/i', $line, $m)) {
                $entry['overview'] = trim($m[1]);
                $mode = 'overview';
            } elseif (preg_match('/^[-•]\s+(.+)$/u', $line, $m)) {
                $entry['bullet_points'][] = trim($m[1]);
                $mode = 'bullets';
            } else {
                if ($mode === 'headline') {
                    $entry['product_headline'] .= ' ' . $line;
                } elseif ($mode === 'overview') {
                    $entry['overview'] .= ' ' . $line;
                }
            }
        }
        if (!empty($entry['entry_id'])) {
            $entries[] = $entry;
        }
    }
    return $entries;
}

/* ---------------------------------------------------------------
 * API 1 — AI Summarise
 * Endpoint : https://api1-uat.competiscan.com/ai-powersearch-uat/v1/ai_summarise
 * Request  : POST JSON  { "entry_ids": ["id1", "id2"] }
 * Response : { "success": true,
 *              "summary": "Entry ID: …\nProduct Headline: …\nOverview: …\n- …",
 *              "sources": [{ "entry_id", "headline", "image_url", "default_image_url" }],
 *              "meta": { "total_entries": N, "query_time": "…" } }
 * --------------------------------------------------------------- */
$AI_SUMMARISE_URL = 'https://api1-uat.competiscan.com/ai-powersearch-uat/v1/ai_summarise';
$summariseJson    = json_encode(['entry_ids' => $selected_entry_ids]);

$ch = curl_init($AI_SUMMARISE_URL);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
curl_setopt($ch, CURLOPT_POST, 1);
curl_setopt($ch, CURLOPT_POSTFIELDS, $summariseJson);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
curl_setopt($ch, CURLOPT_TIMEOUT, 80);
$response1 = curl_exec($ch);
if (curl_error($ch)) {
    $ai_error = curl_error($ch);
} else {
    $aiData = json_decode($response1, true);
    if (isset($aiData['success']) && !$aiData['success'] && !empty($aiData['message'])) {
        $ai_error = $aiData['message'];
    }
    if (!empty($aiData['success']) && !empty($aiData['summary'])) {
        $ai_summary_data = parseSummaryText($aiData['summary']);
        /* Attach image URLs from sources array */
        $sourcesMap = [];
        if (!empty($aiData['sources'])) {
            foreach ($aiData['sources'] as $src) {
                $sourcesMap[$src['entry_id']] = $src;
            }
        }
        foreach ($ai_summary_data as &$sEntry) {
            if (isset($sourcesMap[$sEntry['entry_id']])) {
                $src = $sourcesMap[$sEntry['entry_id']];
                $sEntry['image_url'] = !empty($src['image_url'])
                    ? $src['image_url']
                    : (!empty($src['default_image_url']) ? $src['default_image_url'] : '');
            }
        }
        unset($sEntry);
        if (!empty($aiData['meta']['found_count'])) {
            $search_num_of_rows = (int)$aiData['meta']['found_count'];
        }
    }
}
curl_close($ch);

/* ---------------------------------------------------------------
 * API 2 — AI Recommendation
 * Endpoint : https://api1-uat.competiscan.com/ai-powersearch-uat/v1//ai_recommandation
 * Request  : POST JSON  { "entry_id": ["id1", "id2"], "top_n": 10 }
 * Response : { "success": true,
 *              "results": [{ "entry_id", "product_headline", "product_name",
 *                            "score", "selected_entry_id" }] }
 * --------------------------------------------------------------- */
$AI_RECOMMEND_URL = 'https://api1-uat.competiscan.com/ai-powersearch-uat/v1//ai_recommandation';
$recommendJson    = json_encode(['entry_id' => $selected_entry_ids, 'top_n' => 10]);

$ch2 = curl_init($AI_RECOMMEND_URL);
curl_setopt($ch2, CURLOPT_SSL_VERIFYPEER, true);
curl_setopt($ch2, CURLOPT_SSL_VERIFYHOST, 2);
curl_setopt($ch2, CURLOPT_FOLLOWLOCATION, true);
curl_setopt($ch2, CURLOPT_POST, 1);
curl_setopt($ch2, CURLOPT_POSTFIELDS, $recommendJson);
curl_setopt($ch2, CURLOPT_RETURNTRANSFER, 1);
curl_setopt($ch2, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
curl_setopt($ch2, CURLOPT_TIMEOUT, 60);
$response2 = curl_exec($ch2);
if (!curl_error($ch2)) {
    $recData = json_decode($response2, true);
    if (!empty($recData['success']) && !empty($recData['results'])) {
        foreach ($recData['results'] as $r) {
            $ai_recommendations[] = [
                'entry_id'     => $r['entry_id']         ?? '',
                'headline'     => $r['product_headline'] ?? '',
                'product_name' => $r['product_name']     ?? '',
                'score'        => $r['score']            ?? 0,
            ];
        }
    }
}
curl_close($ch2);

/* Suggested questions — static set contextualised by the selected entries */
$ai_suggested_questions = !empty($selected_entry_ids)
    ? [
        'Summarise all selected entries in one paragraph.',
        'What are the common themes across these entries?',
        'Which entry has the most compelling offer?',
        'Show me related entries from the last 30 days.',
        'What media channels are used in these campaigns?',
    ]
    : [
        'Share the data that are related to direct mail in 2026 Jan?',
        'Which Capital One campaigns focused on rewards?',
        'Show entries added in the last 7 days from Banking sector',
        'What are the common themes across these email campaigns?',
    ];

$PAGE_HEADING = "Search Results";
$TITLE = "Competiscan $PAGE_HEADING";
$HEAD = '<script src="includes/fullresults.js?v=20100126" type="text/JavaScript"></script>
<script src="includes/swfobject.js" type="text/javascript"></script>
<script src="includes/preview.js?v=20131201" type="text/JavaScript"></script>
<script type="text/JavaScript">
<!--
function intitalizeVars(){
    pdfsearch = \'\';';
if ($_SESSION['sess_plevel'] > 0) {
    $HEAD .= '
    is_admin = true;';
} else {
    $HEAD .= '
    is_admin = false;';
}
$HEAD .= '
}
//-->
</script>';
$BODYTAG = ' onload="intitalizeVars();"';

$show_header_top = false;
if (!empty($_SESSION['sess_username'])) {
    $page_permission = getPagePermission();
    if (!empty($_SESSION['sess_search_page_permission'])) {
        $page_permission = $_SESSION['sess_search_page_permission'];
    }
    if (!empty($page_permission) AND in_array('power_search', $page_permission)) {
        $show_header_top = true;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="author" content="Competiscan">
    <title><?php echo isset($TITLE) ? htmlspecialchars($TITLE) : 'Competiscan'; ?></title>
    <link href="css/bootstrap.min.css" rel="stylesheet">
    <link href="css/custom.css" rel="stylesheet">
    <link href='https://fonts.googleapis.com/css?family=Open+Sans:300italic,400italic,600italic,700italic,400,300,600,700|Open+Sans+Condensed:300,700,300italic' rel='stylesheet' type='text/css'>
    <link rel="shortcut icon" href="/favicon.ico" />
    <link href="includes/competiscan_stylesheet.css?v=20100318" rel="stylesheet" type="text/css" />
    <script src="includes/jsFunctions.js?v=20090601"></script>
    <script src="includes/ajax.js?v=20090601"></script>
    <script>window.jQuery || document.write('<script src="js/jquery.js">\x3C/script>')</script>
    <?php echo isset($HEAD) ? $HEAD : '' ?>
<style>
/* ── AI Summary Page Styles ── */
.ai-section-header {
    background: #4a4a9a;
    color: #fff;
    padding: 8px 14px;
    font-size: 13px;
    font-weight: bold;
    display: flex;
    align-items: center;
    justify-content: space-between;
    cursor: pointer;
    border-radius: 3px 3px 0 0;
}
.ai-section-header .toggle-arrow {
    margin-right: 6px;
    transition: transform 0.2s;
}
.ai-section-header .btn-back-records {
    background: #fff;
    color: #333;
    border: 1px solid #ccc;
    border-radius: 3px;
    padding: 3px 10px;
    font-size: 12px;
    text-decoration: none;
    white-space: nowrap;
}
.ai-section-header .btn-back-records:hover {
    background: #f0f0f0;
}
.ai-content-area {
    border: 1px solid #d0d0e0;
    border-top: none;
    padding: 0;
    background: #fff;
}
/* Left summarisation panel */
.ai-left-panel {
    padding: 16px 18px;
    border-right: 1px solid #e0e0e0;
}
.ai-left-panel h4 {
    font-size: 14px;
    font-weight: bold;
    color: #222;
    margin: 0 0 14px 0;
    padding-bottom: 6px;
    border-bottom: 1px solid #eee;
}
.ai-entry {
    margin-bottom: 22px;
    padding-bottom: 18px;
    border-bottom: 1px solid #f0f0f0;
}
.ai-entry:last-child {
    border-bottom: none;
}
.ai-entry-id {
    font-size: 12px;
    font-weight: bold;
    color: #333;
    margin-bottom: 4px;
}
.ai-entry-headline {
    font-size: 13px;
    color: #333;
    margin-bottom: 4px;
}
.ai-entry-headline strong {
    font-weight: bold;
}
.ai-entry-overview {
    font-size: 12px;
    color: #444;
    margin-bottom: 6px;
}
.ai-entry ul {
    margin: 0 0 0 20px;
    padding: 0;
}
.ai-entry ul li {
    font-size: 12px;
    color: #444;
    line-height: 1.6;
    margin-bottom: 2px;
}
/* Right recommendation panel */
.ai-right-panel {
    padding: 12px 14px;
    background: #fafafa;
}
.ai-right-panel .rec-header {
    font-size: 12px;
    font-weight: bold;
    color: #555;
    letter-spacing: 0.5px;
    text-transform: uppercase;
    margin-bottom: 6px;
    padding-bottom: 4px;
    border-bottom: 1px solid #e0e0e0;
}
.rec-count {
    font-size: 11px;
    color: #888;
    font-weight: normal;
    margin-left: 4px;
}
.rec-item {
    background: #e8f5ef;
    border: 1px solid #c5e0d0;
    border-radius: 3px;
    padding: 6px 8px;
    margin-bottom: 5px;
    cursor: pointer;
    transition: background 0.15s;
}
.rec-item:hover {
    background: #d4ecdf;
}
.rec-item .rec-entry-id {
    font-size: 12px;
    font-weight: bold;
    color: #2a7a50;
    margin-bottom: 2px;
}
.rec-item .rec-headline {
    font-size: 11px;
    color: #555;
    line-height: 1.35;
}
/* Suggested questions */
.ai-questions-section {
    border: 1px solid #d0d0e0;
    border-top: 1px solid #eee;
    padding: 14px 18px 10px;
    background: #fff;
}
.ai-questions-section ol {
    margin: 0 0 0 18px;
    padding: 0;
}
.ai-questions-section ol li {
    font-size: 12px;
    color: #0055cc;
    line-height: 1.8;
    cursor: pointer;
    text-decoration: none;
}
.ai-questions-section ol li:hover {
    text-decoration: underline;
}
/* Chat input */
.ai-chat-bar {
    display: flex;
    align-items: center;
    border: 1px solid #d0d0e0;
    border-top: none;
    padding: 10px 14px;
    background: #fff;
    gap: 10px;
}
.ai-chat-bar input[type="text"] {
    flex: 1;
    border: 1px solid #ccc;
    border-radius: 4px;
    padding: 8px 12px;
    font-size: 13px;
    color: #666;
    outline: none;
}
.ai-chat-bar input[type="text"]:focus {
    border-color: #0055cc;
}
.btn-ask {
    background: #0055cc;
    color: #fff;
    border: none;
    border-radius: 4px;
    padding: 8px 18px;
    font-size: 13px;
    font-weight: bold;
    cursor: pointer;
    white-space: nowrap;
}
.btn-ask:hover {
    background: #0044aa;
}
/* New badge */
.badge-new {
    display: inline-block;
    background: #fff;
    border: 1px solid #aaa;
    border-radius: 10px;
    font-size: 10px;
    color: #555;
    padding: 1px 7px;
    vertical-align: middle;
    margin-left: 4px;
}
/* AI response area */
#ai-chat-response {
    border: 1px solid #d0d0e0;
    border-top: none;
    background: #f8f8fb;
    padding: 12px 18px;
    font-size: 12px;
    color: #333;
    display: none;
    white-space: pre-wrap;
}
.ai-loading {
    color: #888;
    font-style: italic;
}
/* Spinner */
#overlay {
    background: #ffffff;
    color: #666666;
    position: fixed;
    height: 100%;
    width: 100%;
    z-index: 5000;
    top: 0;
    left: 0;
    float: left;
    text-align: center;
    padding-top: 25%;
    opacity: .80;
}
.spinner {
    margin: 0 auto;
    height: 64px;
    width: 64px;
    animation: rotate 0.8s infinite linear;
    border: 5px solid #00a4e4;
    border-right-color: transparent;
    border-radius: 50%;
}
@keyframes rotate {
    0%   { transform: rotate(0deg); }
    100% { transform: rotate(360deg); }
}
.pagination { display: inline-block; }
.pagination a { color: black; float: left; padding: 8px 16px; text-decoration: none; }
</style>
</head>
<body <?php echo isset($BODYTAG) ? $BODYTAG : ''; ?>>
<div class="loader" style="display:none;"></div>

<!-- Navigation -->
<nav class="navbar navbar-default navbar-fixed-top" role="navigation">
    <div class="container">
        <div class="navbar-header page-scroll">
            <button type="button" class="navbar-toggle" data-toggle="collapse" data-target=".navbar-ex1-collapse">
                <span class="sr-only">Toggle navigation</span>
                <span class="icon-bar"></span>
                <span class="icon-bar"></span>
                <span class="icon-bar"></span>
            </button>
            <a class="navbar-brand page-scroll" id="logo" href="/">
                <img src="/images/competiscan-logo.png" alt="Competiscan logo">
            </a>
        </div>
        <div class="collapse navbar-collapse navbar-ex1-collapse">
            <ul class="nav navbar-nav">
                <?php include('./nav-common.php') ?>
            </ul>
        </div>
    </div>
</nav>

<div id="titlebar">
    <div class="container">
        <h1><?php echo isset($PAGE_HEADING) ? $PAGE_HEADING : ''; ?></h1>
        <div id="breadcrumbs">
            <span><a href="/">Competiscan</a></span>
            <span class="separator">/</span>
            <span class="current"><?php echo isset($PAGE_HEADING) ? $PAGE_HEADING : ''; ?></span>
        </div>
    </div>
</div>

<div id="content" class="container">
<?php if (!empty($_SESSION['sess_username'])) : ?>
<?php if ($show_header_top) : ?>
    <table cellspacing="0" class="searchMenutab">
        <tr>
            <td><a href="emailAlerts.php" title="Your Search Settings">Email Alerts</a></td>
            <td><a href="savedsearch.php" title="Your Saved Search">Saved Searches</a></td>
            <td><a href="baskets.php" title="Export Baskets">Export Baskets</a></td>
            <td><a href="fullsearch.php?searchview=2" title="Power Search">Power Search</a></td>
            <td><a href="lastSearch.php" title="View the last search performed by you">Last Search</a></td>
            <td><a href="lastResult.php" title="View results of the last search performed by you">Last Results</a></td>
        </tr>
    </table>
<?php endif; ?>
<?php endif; ?>

<div id="page">
<div class="headings" id="pcontainer"><strong>Welcome: <?php echo htmlspecialchars($_SESSION['sess_username']); ?></strong></div>
<hr />

<div style="clear:both;height:12px;">&nbsp;</div>

<!-- AI Summarise Output Section -->
<div class="ai-section-header" id="ai-section-toggle">
    <span>
        <span class="toggle-arrow" id="toggle-arrow">&#9660;</span>
        AI Summarise output
    </span>
    <a href="javascript:history.back();" class="btn-back-records">&larr; Back to Records</a>
</div>

<div class="ai-content-area" id="ai-section-body">
    <div class="row" style="margin:0;">
        <!-- Left: Summarisation Output -->
        <div class="col-md-8 col-sm-8" style="padding:0;">
            <div class="ai-left-panel">
                <h4>Summarisation Output</h4>
                <?php if (!empty($ai_error)) : ?>
                    <p class="bodytext" style="color:#c00;"><strong>API Error:</strong> <?php echo htmlspecialchars($ai_error); ?></p>
                <?php elseif (!empty($ai_summary_data)) : ?>
                    <?php foreach ($ai_summary_data as $entry) : ?>
                    <div class="ai-entry">
                        <?php if (!empty($entry['image_url'])) : ?>
                        <img src="<?php echo htmlspecialchars($entry['image_url'], ENT_QUOTES); ?>"
                             alt="" style="float:right;max-width:80px;max-height:60px;margin:0 0 6px 10px;border:1px solid #ddd;" />
                        <?php endif; ?>
                        <div class="ai-entry-id">Entry ID: <?php echo htmlspecialchars($entry['entry_id']); ?></div>
                        <div class="ai-entry-headline">
                            <strong>Product Headline:</strong> <?php echo htmlspecialchars($entry['product_headline']); ?>
                        </div>
                        <div class="ai-entry-overview">
                            <strong>Overview:</strong> <?php echo htmlspecialchars($entry['overview']); ?>
                        </div>
                        <?php if (!empty($entry['bullet_points'])) : ?>
                        <ul>
                            <?php foreach ($entry['bullet_points'] as $point) : ?>
                            <li><?php echo htmlspecialchars($point); ?></li>
                            <?php endforeach; ?>
                        </ul>
                        <?php endif; ?>
                        <div style="clear:both;"></div>
                    </div>
                    <?php endforeach; ?>
                <?php elseif (!empty($selected_entry_ids)) : ?>
                    <p class="bodytext">No summarisation data returned from API.</p>
                <?php else : ?>
                    <p class="bodytext">No entries selected. Please go back and select entries to summarise.</p>
                <?php endif; ?>
            </div>
        </div>

        <!-- Right: Recommendation -->
        <div class="col-md-4 col-sm-4" style="padding:0;">
            <div class="ai-right-panel">
                <div class="rec-header">
                    RECOMMENDATION
                    <?php if (!empty($ai_recommendations)) : ?>
                    <span class="rec-count">(<?php echo count($ai_recommendations); ?>)</span>
                    <?php endif; ?>
                </div>
                <?php if (!empty($ai_recommendations)) : ?>
                <div style="font-size:11px;color:#666;margin-bottom:6px;">Recommended (<?php echo count($ai_recommendations); ?>)</div>
                    <?php foreach ($ai_recommendations as $rec) : ?>
                    <div class="rec-item" onclick="fillQuestion('Tell me about entry <?php echo htmlspecialchars($rec['entry_id'], ENT_QUOTES); ?>')">
                        <div class="rec-entry-id"><?php echo htmlspecialchars($rec['entry_id']); ?></div>
                        <div class="rec-headline"><?php echo htmlspecialchars($rec['headline']); ?></div>
                    </div>
                    <?php endforeach; ?>
                <?php else : ?>
                    <p class="bodytext" style="font-size:12px;">No recommendations available.</p>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- Suggested Questions -->
<div class="ai-questions-section" style="display:none;">
<?php if (!empty($ai_suggested_questions)) : ?>
    <ol>
        <?php foreach ($ai_suggested_questions as $idx => $question) : ?>
        <li onclick="fillQuestion(<?php echo json_encode($question); ?>)">
            <?php echo htmlspecialchars($question); ?>
        </li>
        <?php endforeach; ?>
    </ol>
<?php endif; ?>
</div>

<!-- Chat Input -->
<div class="ai-chat-bar" style="display:none;">
    <input type="text" id="ai-user-question" placeholder="Ask me anything about these records..." />
    <button class="btn-ask" onclick="askAI()">Ask Me Anything!</button>
</div>
<div id="ai-chat-response"></div>

<div style="clear:both;height:10px;">&nbsp;</div>

</div><!-- /#page -->

<input type="hidden" id="ssid_val" value="<?php echo (int)$ssid; ?>" />
<input type="hidden" id="bid_val" value="<?php echo (int)$bid; ?>" />
<input type="hidden" id="sort_val" value="<?php echo (int)$sort; ?>" />
<input type="hidden" id="posteddata_val" value='<?php echo htmlspecialchars($posteddata, ENT_QUOTES); ?>' />
<input type="hidden" id="entry_ids_val" value='<?php echo htmlspecialchars(implode(',', $selected_entry_ids), ENT_QUOTES); ?>' />

</div><!-- /#content -->

<?php include 'footer_bottom.php'; ?>

<div id="overlay" style="display:none;">
    <div class="spinner"></div>
    <br/>
    <div class="progressCounter"></div>
</div>

<script>
/* Toggle AI section */
document.getElementById('ai-section-toggle').addEventListener('click', function(e) {
    if (e.target.classList.contains('btn-back-records') || e.target.closest('.btn-back-records')) return;
    var body = document.getElementById('ai-section-body');
    var arrow = document.getElementById('toggle-arrow');
    if (body.style.display === 'none') {
        body.style.display = 'block';
        arrow.innerHTML = '&#9660;';
    } else {
        body.style.display = 'none';
        arrow.innerHTML = '&#9658;';
    }
});

/* Fill chat input from suggested question or recommendation */
function fillQuestion(text) {
    document.getElementById('ai-user-question').value = text;
    document.getElementById('ai-user-question').focus();
}

/* Ask AI via AJAX */
function askAI() {
    var question = document.getElementById('ai-user-question').value.trim();
    if (!question) return;

    var responseDiv = document.getElementById('ai-chat-response');
    responseDiv.style.display = 'block';
    responseDiv.innerHTML = '<span class="ai-loading">Thinking...</span>';

    var posteddata = document.getElementById('posteddata_val').value;
    var ssid       = document.getElementById('ssid_val').value;
    var entry_ids  = document.getElementById('entry_ids_val').value;

    $('#overlay').css("display", "block");

    $.ajax({
        type: 'POST',
        url: 'ajax_ai_summary.php',
        data: {
            question:  question,
            post_data: posteddata,
            ssid:      ssid,
            entry_ids: entry_ids,
            action:    'ask_ai'
        },
        success: function(resp) {
            $('#overlay').css("display", "none");
            try {
                var data = JSON.parse(resp);
                responseDiv.innerHTML = data.answer ? data.answer : resp;
            } catch(e) {
                responseDiv.innerHTML = resp;
            }
        },
        error: function() {
            $('#overlay').css("display", "none");
            responseDiv.innerHTML = '<span style="color:red;">An error occurred. Please try again.</span>';
        }
    });
}

/* Ask on Enter key */
document.getElementById('ai-user-question').addEventListener('keypress', function(e) {
    if (e.key === 'Enter') askAI();
});

/* Express Download handler */
<?php $filename_csv = 'Competiscan_Export_' . $currenttime . '_' . date('Y-m-d') . '.csv'; ?>
$('.myExcel_download').click(function() {
    var source = JSON.parse(document.getElementById('posteddata_val').value || '{}');
    var fileName = "<?php echo $filename_csv; ?>";
    $.ajax({
        type: "POST",
        url: "express_download.php",
        data: { post_data: JSON.stringify(source), action: 'express_download' },
        beforeSend: function() { $('#overlay').css("display", "block"); },
        complete: function(resp) {
            var blob = new Blob([resp.responseText], { type: "text/csv" });
            var a = document.createElement('a');
            var url = window.URL.createObjectURL(blob);
            a.href = url;
            a.download = fileName;
            document.body.append(a);
            a.click();
            a.remove();
            window.URL.revokeObjectURL(url);
            $('#overlay').css("display", "none");
        }
    });
});
</script>
</body>
</html>
