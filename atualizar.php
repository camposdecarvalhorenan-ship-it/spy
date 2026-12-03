<?php
/**
 * Atualiza os dados do Painel de Incidentes E&P a partir dos dados abertos da ANP.
 * Rodado pelo Cron Job da Hostinger (4x por dia). Também pode ser aberto no navegador
 * uma vez, para o primeiro carregamento: https://SEUDOMINIO/atualizar.php?chave=SUA_CHAVE
 */

// 1) TROQUE esta chave por uma senha sua (só é exigida quando aberto pelo navegador).
const CHAVE = 'SPY2026xyz';

const BASE = 'https://www.gov.br/anp/pt-br/centrais-de-conteudo/dados-abertos/arquivos/issm/';
const ARQUIVOS = [
    'incidentes.csv',
    'incidentes-tipo.csv',
    'incidentes-classificacao.csv',
    'incidentes-substancias.csv',
    'incidentes-feridos.csv',
];

// Painel Power BI público da ANP (o mesmo link aberto no navegador). O Power BI recebe os
// incidentes antes do CSV dos Dados Abertos; usamos ele só para completar os registros recentes.
const PBI_LINK = 'https://app.powerbi.com/view?r=eyJrIjoiYmEwM2UwMzYtOTM2Zi00ZjBlLWE4NjUtMTRiOGNkNjFmYmNmIiwidCI6IjQ0OTlmNGZmLTI0YTYtNGI0Mi1iN2VmLTEyNGFmY2FkYzkxMyJ9';
const PBI_API_PADRAO = 'https://wabi-brazil-south-d-primary-api.analysis.windows.net';
const PBI_DIAS = 90;   // janela consultada no Power BI (dias para trás)
// Só os campos que já são públicos no incidentes.csv (o modelo do BI tem dados pessoais: não buscar).
const PBI_CAMPOS = [
    'Numero'                      => 'NUM_INCIDENTE',
    'Empresa'                     => 'DSC_EMPRESA',
    'CNPJ'                        => 'NUM_CNPJCOMINI',
    'Instalacao'                  => 'NOM_INSTALACAO',
    'Data_da_primeira_observacao' => 'DAT_PRIMEIRA_OBS',
    'Numero_de_feridos_graves'    => 'NUM_FERIDOSGRAVES',
    'Numero_Fatalidades'          => 'NUM_FATAIDADES',
    'Breve_Descricao_Incidente'   => 'DSC_DESCRICAO',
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

// ---------- Power BI: incidentes recentes que ainda não chegaram ao CSV ----------
$biNome = 'incidentes-bi.csv';
$bi = $status['arquivos'][$biNome] ?? [];
try {
    [$linhas, $atualizadoBi] = buscar_power_bi();
    $noCsv = numeros_csv("$dir/incidentes.csv");
    $novas = array_values(array_filter($linhas, fn($l) => $l['Numero'] !== '' && !isset($noCsv[$l['Numero']])));
    $corpo = csv_bi($novas);
    $hash = sha1($corpo);
    $mudou = ($bi['hash'] ?? '') !== $hash;
    if ($mudou) {
        file_put_contents("$dir/$biNome.tmp", $corpo, LOCK_EX);
        rename("$dir/$biNome.tmp", "$dir/$biNome");
        $bi['alterado_em'] = $agora;
    }
    $bi['hash'] = $hash;
    $bi['bytes'] = strlen($corpo);
    $bi['linhas'] = count($novas);
    $bi['consultados'] = count($linhas);
    $bi['baixado_em'] = $agora;
    $bi['atualizado_bi'] = $atualizadoBi;
    unset($bi['erro'], $bi['erro_em']);
    printf("[OK]   Power BI: %d registros nos últimos %d dias, %d ainda fora do CSV%s\n",
        count($linhas), PBI_DIAS, count($novas), $mudou ? ' (novos dados)' : ' (sem mudança)');
} catch (Throwable $e) {
    $bi['erro'] = $e->getMessage();
    $bi['erro_em'] = $agora;
    echo "[ERRO] Power BI: {$bi['erro']} (mantida a versão anterior)\n";
}
$status['arquivos'][$biNome] = $bi;
$status['bi_ok'] = !isset($bi['erro']);

$status['verificado_em'] = $agora;
$alts = array_filter(array_column($status['arquivos'], 'alterado_em'));
$status['alterado_em'] = $alts ? max($alts) : null;
$status['ok'] = $erros === 0;
file_put_contents($statusArq, json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
echo $erros ? "Concluído com $erros erro(s).\n" : "Concluído.\n";

/** Números de incidente presentes no CSV oficial. */
function numeros_csv(string $arq): array
{
    $nums = [];
    if (!is_file($arq) || !($fh = fopen($arq, 'r'))) return $nums;
    fgets($fh);
    while (($l = fgets($fh)) !== false) {
        if (preg_match('#^"?(\d{4}/\d{3,})[";]#', $l, $m)) $nums[$m[1]] = true;
    }
    fclose($fh);
    return $nums;
}

/** Grava as linhas no mesmo formato (;) do CSV da ANP, só com as colunas que o painel usa. */
function csv_bi(array $linhas): string
{
    $fh = fopen('php://temp', 'w+');
    fputcsv($fh, array_keys(PBI_CAMPOS), ';', '"', '');
    foreach ($linhas as $l) fputcsv($fh, array_values($l), ';', '"', '');
    rewind($fh);
    $out = stream_get_contents($fh);
    fclose($fh);
    return $out;
}

/** POST/GET no Power BI público. */
function pbi_req(string $url, string $chave, ?array $corpo = null): array
{
    $ch = curl_init($url);
    $h = ['X-PowerBI-ResourceKey: ' . $chave, 'Accept: application/json'];
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_CONNECTTIMEOUT => 30,
        CURLOPT_TIMEOUT => 180,
        CURLOPT_ENCODING => '',
        CURLOPT_USERAGENT => 'Mozilla/5.0 (painel-incidentes-ep)',
    ];
    if ($corpo !== null) {
        $h[] = 'Content-Type: application/json';
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = json_encode($corpo, JSON_UNESCAPED_SLASHES);
    }
    $opts[CURLOPT_HTTPHEADER] = $h;
    curl_setopt_array($ch, $opts);
    for ($t = 1; $t <= 3; $t++) {
        $r = curl_exec($ch);
        $cod = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($r !== false && $cod === 200) {
            curl_close($ch);
            $j = json_decode($r, true);
            if (!is_array($j)) throw new RuntimeException('resposta do Power BI não é JSON');
            return $j;
        }
        $erro = $r === false ? curl_error($ch) : "HTTP $cod";
        if ($t < 3) sleep(5 * $t);
    }
    curl_close($ch);
    throw new RuntimeException($erro);
}

/** Servidor (cluster) do Power BI que atende o painel; lido da página pública, com valor padrão. */
function pbi_api(): string
{
    $ch = curl_init(PBI_LINK);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_ENCODING => '', CURLOPT_USERAGENT => 'Mozilla/5.0']);
    $html = (string)curl_exec($ch);
    curl_close($ch);
    if (preg_match('#https://(wabi-[a-z0-9-]+)-redirect\.analysis\.windows\.net#', $html, $m)) {
        return 'https://' . $m[1] . '-api.analysis.windows.net';
    }
    return PBI_API_PADRAO;
}

/**
 * Consulta a tabela INCIDENTES do modelo do painel e devolve [linhas, data de atualização do BI].
 * Usa a mesma API que o navegador usa para desenhar o painel público (não é oficial: pode mudar).
 */
function buscar_power_bi(): array
{
    $r = json_decode(base64_decode(explode('r=', PBI_LINK, 2)[1] ?? ''), true);
    $chave = $r['k'] ?? '';
    if (!$chave) throw new RuntimeException('link do Power BI inválido');
    $api = pbi_api();

    $info = pbi_req("$api/public/reports/$chave/modelsAndExploration?preferReadOnlySession=true", $chave);
    $modelo = $info['models'][0] ?? null;
    if (!$modelo) throw new RuntimeException('modelo do Power BI não encontrado');

    $desde = date('Y-m-d', strtotime('-' . PBI_DIAS . ' days'));
    $col = fn($p) => ['Column' => ['Expression' => ['SourceRef' => ['Source' => 'i']], 'Property' => $p], 'Name' => "INCIDENTES.$p"];
    $q = ['Version' => 2,
        'From' => [['Name' => 'i', 'Entity' => 'INCIDENTES', 'Type' => 0]],
        'Select' => array_map($col, array_values(PBI_CAMPOS)),
        'Where' => [['Condition' => ['Comparison' => ['ComparisonKind' => 2,
            'Left' => ['Column' => ['Expression' => ['SourceRef' => ['Source' => 'i']], 'Property' => 'DAT_PRIMEIRA_OBS']],
            'Right' => ['Literal' => ['Value' => "datetime'{$desde}T00:00:00'"]]]]]]];
    $corpo = ['version' => '1.0.0', 'cancelQueries' => [], 'modelId' => $modelo['id'],
        'queries' => [['QueryId' => '', 'Query' => ['Commands' => [['SemanticQueryDataShapeCommand' => [
            'Query' => $q,
            'Binding' => ['Primary' => ['Groupings' => [['Projections' => range(0, count(PBI_CAMPOS) - 1)]]],
                'DataReduction' => ['DataVolume' => 3, 'Primary' => ['Window' => ['Count' => 30000]]], 'Version' => 1],
        ]]]]]]];
    $resp = pbi_req("$api/public/reports/querydata?synchronous=true", $chave, $corpo);
    $res = $resp['results'][0]['result']['data'] ?? null;
    if (!$res || isset($res['dsr']['DataShapes'][0]['odata.error'])) {
        throw new RuntimeException('consulta recusada pelo Power BI (o painel pode ter mudado)');
    }
    $linhas = [];
    foreach (pbi_decodificar($res['dsr']) as $v) {
        $l = [];
        $i = 0;
        foreach (PBI_CAMPOS as $nome => $_) {
            $x = $v[$i++];
            if ($nome === 'Data_da_primeira_observacao') {
                $x = is_numeric($x) ? gmdate('d-m-Y', intdiv((int)$x, 1000)) : '';
            } elseif ($nome === 'CNPJ') {
                $x = preg_replace('/\D/', '', (string)$x);
            }
            $l[$nome] = trim((string)$x);
        }
        $linhas[] = $l;
    }
    if (!$linhas) throw new RuntimeException('o Power BI não devolveu registros');
    return [$linhas, $modelo['LastRefreshTime'] ?? null];
}

/** Descompacta o formato DSR do Power BI (R = repete valor anterior, Ø = nulo, DN = dicionário). */
function pbi_decodificar(array $dsr): array
{
    $ds = $dsr['DS'][0] ?? [];
    $dic = $ds['ValueDicts'] ?? [];
    $dm = $ds['PH'][0] ?? [];
    $dm = reset($dm) ?: [];
    if (!$dm || empty($dm[0]['S'])) return [];
    $S = $dm[0]['S'];
    $n = count($S);
    $ant = array_fill(0, $n, null);
    $out = [];
    foreach ($dm as $row) {
        $R = $row['R'] ?? 0;
        $N = $row['Ø'] ?? 0;
        $C = $row['C'] ?? [];
        $k = 0;
        $cur = [];
        for ($i = 0; $i < $n; $i++) {
            if ($R >> $i & 1) $v = $ant[$i];
            elseif ($N >> $i & 1) $v = null;
            else {
                $v = $C[$k++] ?? null;
                if (isset($S[$i]['DN']) && is_int($v)) $v = $dic[$S[$i]['DN']][$v] ?? null;
            }
            $cur[] = $v;
        }
        $ant = $cur;
        $out[] = $cur;
    }
    if (empty($ds['IC'])) {
        // IC = "is complete"; falso quando o Power BI cortou o resultado pelo limite de linhas.
        echo "[AVISO] Power BI: resultado truncado, reduza PBI_DIAS\n";
    }
    return $out;
}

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
