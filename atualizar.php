<?php
/**
 * Atualiza os dados do Painel de Incidentes E&P a partir dos dados abertos da ANP.
 * Rodado pelo Cron Job da Hostinger (4x por dia). Também pode ser aberto no navegador
 * uma vez, para o primeiro carregamento: https://SEUDOMINIO/atualizar.php?chave=SUA_CHAVE
 */

// 1) TROQUE esta chave por uma senha sua (só é exigida quando aberto pelo navegador).
const CHAVE = 'troque-esta-chave';

const BASE = 'https://www.gov.br/anp/pt-br/centrais-de-conteudo/dados-abertos/arquivos/issm/';
const ARQUIVOS = [
    'incidentes.csv',
    'incidentes-tipo.csv',
    'incidentes-classificacao.csv',
    'incidentes-substancias.csv',
    'incidentes-feridos.csv',
];

date_default_timezone_set('America/Sao_Paulo');
set_time_limit(600);

if (PHP_SAPI !== 'cli') {
    if (!hash_equals(CHAVE, (string)($_GET['chave'] ?? '')) || CHAVE === 'troque-esta-chave') {
        http_response_code(403);
        exit("Acesso negado. Defina a CHAVE no arquivo e use ?chave=...\n");
    }
    header('Content-Type: text/plain; charset=utf-8');
}

$base = getenv('ANP_BASE') ?: BASE;   // permite testar com outra origem
// Os dados ficam FORA do public_html (o deploy do GitHub substitui a pasta do site).
$dir = getenv('PAINEL_DADOS') ?: dirname(__DIR__) . '/painel-dados';
if (!is_dir($dir) && !mkdir($dir, 0755, true)) exit("Não foi possível criar a pasta $dir\n");

$statusArq = "$dir/status.json";
$status = is_file($statusArq) ? (json_decode(file_get_contents($statusArq), true) ?: []) : [];
$status['arquivos'] = $status['arquivos'] ?? [];
$agora = date('c');
$erros = 0;

foreach (ARQUIVOS as $nome) {
    [$corpo, $erro] = baixar($base . $nome);

    if ($erro === null) {
        $primeira = strtok($corpo, "\n");
        if (stripos($primeira, 'numero') === false || ltrim($corpo)[0] === '<') {
            $erro = 'conteúdo inesperado (não parece o CSV da ANP)';
        }
    }

    $info = $status['arquivos'][$nome] ?? [];
    if ($erro !== null) {
        $erros++;
        $info['erro'] = $erro;
        $info['erro_em'] = $agora;
        echo "[ERRO] $nome: $erro (mantida a versão anterior)\n";
    } else {
        if (!mb_check_encoding($corpo, 'UTF-8')) {
            $corpo = mb_convert_encoding($corpo, 'UTF-8', 'Windows-1252');
        }
        $corpo = preg_replace('/^\xEF\xBB\xBF/', '', $corpo);
        $hash = sha1($corpo);
        $mudou = ($info['hash'] ?? '') !== $hash;
        if ($mudou) {
            $tmp = "$dir/$nome.tmp";
            file_put_contents($tmp, $corpo, LOCK_EX);
            rename($tmp, "$dir/$nome");
            $info['alterado_em'] = $agora;
        }
        $info['hash'] = $hash;
        $info['bytes'] = strlen($corpo);
        $info['linhas'] = max(0, substr_count($corpo, "\n"));
        $info['baixado_em'] = $agora;
        unset($info['erro'], $info['erro_em']);
        printf("[OK]   %s: %s KB%s\n", $nome, number_format($info['bytes'] / 1024, 0, ',', '.'), $mudou ? ' (novos dados)' : ' (sem mudança)');
    }
    $status['arquivos'][$nome] = $info;
}

$status['verificado_em'] = $agora;
$alts = array_filter(array_column($status['arquivos'], 'alterado_em'));
$status['alterado_em'] = $alts ? max($alts) : null;
$status['ok'] = $erros === 0;
file_put_contents($statusArq, json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
echo $erros ? "Concluído com $erros erro(s).\n" : "Concluído.\n";

function baixar(string $url): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_CONNECTTIMEOUT => 30,
        CURLOPT_TIMEOUT => 240,
        CURLOPT_ENCODING => '',
        CURLOPT_USERAGENT => 'Mozilla/5.0 (painel-incidentes-ep)',
    ]);
    for ($tentativa = 1; $tentativa <= 3; $tentativa++) {
        $corpo = curl_exec($ch);
        $cod = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $proto = parse_url($url, PHP_URL_SCHEME);
        if ($corpo !== false && ($cod === 200 || $proto === 'file') && strlen($corpo) > 50) {
            curl_close($ch);
            return [$corpo, null];
        }
        $erro = $corpo === false ? curl_error($ch) : "HTTP $cod";
        sleep(5 * $tentativa);
    }
    curl_close($ch);
    return [null, $erro];
}
