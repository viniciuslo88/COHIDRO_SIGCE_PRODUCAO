<?php
header('Content-Type: text/plain; charset=UTF-8');
echo "docroot=" . ($_SERVER['DOCUMENT_ROOT'] ?? '') . "\n";
echo "auto_prepend_file=" . ini_get('auto_prepend_file') . "\n";
echo "cookie_coh_sso=" . (isset($_COOKIE['coh_sso']) ? 'SIM' : 'NAO') . "\n";
echo "https=" . (!empty($_SERVER['HTTPS']) ? $_SERVER['HTTPS'] : 'off') . "\n";
echo "host=" . ($_SERVER['HTTP_HOST'] ?? '') . "\n";
