<?php
// Entrega os dados ao painel (só para quem digitou a senha).
require __DIR__ . '/auth.php';
exigir_login_api();
session_write_close();
$permitidos = [
  'classificacao.json'           => 'application/json; charset=utf-8',
  'status.json'                  => 'application/json; charset=utf-8',
  'incidentes.csv'               => 'text/csv; charset=utf-8',
  'incidentes-tipo.csv'          => 'text/csv; charset=utf-8',
  'incidentes-classificacao.csv' => 'text/csv; charset=utf-8',
  'incidentes-substancias.csv'   => 'text/csv; charset=utf-8',
  'incidentes-feridos.csv'       => 'text/csv; charset=utf-8',
  'incidentes-bi.csv'            => 'text/csv; charset=utf-8',
  'incidentes-bi-tipo.csv'       => 'text/csv; charset=utf-8',
];
$f = (string)($_GET['f'] ?? '');
$arq = $f === 'classificacao.json'
    ? __DIR__ . '/dados/classificacao.json'
    : (getenv('PAINEL_DADOS') ?: dirname(__DIR__) . '/painel-dados') . '/' . $f;
if (!isset($permitidos[$f]) || !is_file($arq)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Arquivo não encontrado. Rode o atualizar.php.');
}
$mtime = filemtime($arq);
$etag = '"' . md5($f . $mtime . filesize($arq)) . '"';
header('Content-Type: ' . $permitidos[$f]);
header('X-Content-Type-Options: nosniff');
header('ETag: ' . $etag);
header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
header($f === 'status.json' ? 'Cache-Control: no-cache, no-store, must-revalidate' : 'Cache-Control: private, max-age=300');
if (trim($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) { http_response_code(304); exit; }
if (!ini_get('zlib.output_compression') && str_contains($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '', 'gzip')) ob_start('ob_gzhandler');
readfile($arq);
