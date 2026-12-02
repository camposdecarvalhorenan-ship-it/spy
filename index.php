<?php
require __DIR__ . '/auth.php';
exigir_login();
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
readfile(__DIR__ . '/painel.html');
