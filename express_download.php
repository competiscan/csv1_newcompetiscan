<?php
error_reporting(0);
ini_set('display_errors', 0);
ini_set('memory_limit', '-1'); // unlimited — large CSV can exceed default 128M/256M
set_time_limit(0);

ob_start();
require_once 'includes/dbcon.php';
ob_end_clean();

if (isset($_REQUEST['action']) && $_REQUEST['action'] === 'express_download') {
    $API_DOWNLOADURL = API_DOWNLOADURL;
    $posted_jsondata = $_REQUEST['post_data'] ?? '';

    error_log('[express_download] URL: ' . $API_DOWNLOADURL);
    error_log('[express_download] postdata: ' . $posted_jsondata);

    if (!empty($posted_jsondata) && $posted_jsondata !== '{}' && $posted_jsondata !== 'null') {
        /* Stream the API response directly to the client instead of
           buffering it in PHP memory — avoids OOM on large exports. */
        $ch_download = curl_init($API_DOWNLOADURL);
        curl_setopt($ch_download, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch_download, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch_download, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch_download, CURLOPT_POST,           1);
        curl_setopt($ch_download, CURLOPT_POSTFIELDS,     $posted_jsondata);
        curl_setopt($ch_download, CURLOPT_HTTPHEADER,     ['Content-Type: application/json']);
        curl_setopt($ch_download, CURLOPT_TIMEOUT,        300);
        /* Write each chunk directly to stdout as it arrives */
        curl_setopt($ch_download, CURLOPT_WRITEFUNCTION, function($ch, $data) {
            echo $data;
            return strlen($data);
        });

        curl_exec($ch_download);
        $curl_err  = curl_error($ch_download);
        $http_code = curl_getinfo($ch_download, CURLINFO_HTTP_CODE);
        curl_close($ch_download);

        error_log('[express_download] HTTP ' . $http_code . ' | curl_err: ' . $curl_err);

        if ($curl_err) {
            /* If curl failed, nothing useful was sent yet — output the error */
            echo 'Download error: ' . $curl_err;
        }
    } else {
        http_response_code(400);
        error_log('[express_download] Empty/invalid postdata: ' . $posted_jsondata);
        echo 'No valid search criteria provided. postdata=' . $posted_jsondata;
    }
}
