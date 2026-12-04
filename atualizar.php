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
// Tipologia oficial de cada incidente (mesmas colunas do incidentes-tipo.csv).
const PBI_CAMPOS_TIPO = [
    'Numero'                      => 'NUM_INCIDENTE',
    'Tipo_de_incidente'           => 'NOM_TIPO_INCIDENTE',
    'DSC_GRAVIDADE_TIPO'          => 'DSC_GRAVIDADE_TIPO',
    'DSC_QUASE_ACIDENTE_ACIDENTE' => 'DSC_QUASE_ACIDENTE_ACIDENTE',
];

date_default_timezone_set('America/Sao_Paulo');
set_time_limit(600);

// Acesso pelo navegador = há uma requisição HTTP. O Cron da Hostinger pode rodar o PHP como CGI
// (PHP_SAPI = 'cgi-fcgi'), sem requisição HTTP: nesse caso não se pede a chave.
$viaWeb = PHP_SAPI !== 'cli' && isset($_SERVER['REQUEST_METHOD']);
if ($viaWeb) {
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

// ---------- Power BI: incidentes recentes (e seus tipos) que ainda não chegaram aos CSVs ----------
try {
    [$linhas, $tipos, $atualizadoBi] = buscar_power_bi();
    $noCsv = numeros_csv("$dir/incidentes.csv");
    $novas = array_values(array_filter($linhas, fn($l) => $l['Numero'] !== '' && !isset($noCsv[$l['Numero']])));
    $comTipo = numeros_csv("$dir/incidentes-tipo.csv");
    $novosTipos = array_values(array_filter($tipos, fn($l) => $l['Numero'] !== '' && !isset($comTipo[$l['Numero']])));
    $msg = [];
    foreach (['incidentes-bi.csv' => $novas, 'incidentes-bi-tipo.csv' => $novosTipos] as $nome => $rows) {
        $info = $status['arquivos'][$nome] ?? [];
        $corpo = csv_bi($rows, array_keys($nome === 'incidentes-bi.csv' ? PBI_CAMPOS : PBI_CAMPOS_TIPO));
        $hash = sha1($corpo);
        $mudou = ($info['hash'] ?? '') !== $hash;
        if ($mudou) {
            file_put_contents("$dir/$nome.tmp", $corpo, LOCK_EX);
            rename("$dir/$nome.tmp", "$dir/$nome");
            $info['alterado_em'] = $agora;
        }
        $info['hash'] = $hash;
        $info['bytes'] = strlen($corpo);
        $info['linhas'] = count($rows);
        $info['baixado_em'] = $agora;
        $info['atualizado_bi'] = $atualizadoBi;
        unset($info['erro'], $info['erro_em']);
        $status['arquivos'][$nome] = $info;
        $msg[] = $mudou;
    }
    $status['arquivos']['incidentes-bi.csv']['consultados'] = count($linhas);
    printf("[OK]   Power BI: %d registros nos últimos %d dias, %d ainda fora do CSV (%d tipos)%s\n",
        count($linhas), PBI_DIAS, count($novas), count($novosTipos), in_array(true, $msg, true) ? ' (novos dados)' : ' (sem mudança)');
} catch (Throwable $e) {
    foreach (['incidentes-bi.csv', 'incidentes-bi-tipo.csv'] as $nome) {
        $status['arquivos'][$nome]['erro'] = $e->getMessage();
        $status['arquivos'][$nome]['erro_em'] = $agora;
    }
    echo "[ERRO] Power BI: {$e->getMessage()} (mantida a versão anterior)\n";
}
$status['bi_ok'] = !isset($status['arquivos']['incidentes-bi.csv']['erro']);

$status['verificado_em'] = $agora;
$status['origem'] = $viaWeb ? 'navegador' : 'cron';
if (!$viaWeb) $status['cron_em'] = $agora;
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

/** Grava as linhas no mesmo formato (;) dos CSVs da ANP. */
function csv_bi(array $linhas, array $cab): string
{
    $fh = fopen('php://temp', 'w+');
    fputcsv($fh, $cab, ';', '"', '');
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
 * Consulta o modelo do painel e devolve [incidentes, tipos dos incidentes, data de atualização do BI].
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
    $consulta = fn(string $ent, array $campos) => pbi_consulta($api, $chave, (int)$modelo['id'], $ent, $campos, $desde);

    $linhas = [];
    foreach ($consulta('INCIDENTES', PBI_CAMPOS) as $v) {
        $l = array_combine(array_keys(PBI_CAMPOS), $v);
        $d = $l['Data_da_primeira_observacao'];
        $l['Data_da_primeira_observacao'] = is_numeric($d) ? gmdate('d-m-Y', intdiv((int)$d, 1000)) : '';
        $l['CNPJ'] = preg_replace('/\D/', '', (string)$l['CNPJ']);
        $linhas[] = array_map(fn($x) => trim((string)$x), $l);
    }
    if (!$linhas) throw new RuntimeException('o Power BI não devolveu registros');

    $tipos = [];
    foreach ($consulta('INCIDENTES_TIPO', PBI_CAMPOS_TIPO) as $v) {
        $tipos[] = array_map(fn($x) => trim((string)$x), array_combine(array_keys(PBI_CAMPOS_TIPO), $v));
    }
    return [$linhas, $tipos, $modelo['LastRefreshTime'] ?? null];
}

/** Uma consulta à tabela $ent (ligada a INCIDENTES), só com incidentes observados desde $desde. */
function pbi_consulta(string $api, string $chave, int $modelo, string $ent, array $campos, string $desde): array
{
    $col = fn($p) => ['Column' => ['Expression' => ['SourceRef' => ['Source' => 't']], 'Property' => $p], 'Name' => "$ent.$p"];
    $from = [['Name' => 't', 'Entity' => $ent, 'Type' => 0]];
    if ($ent !== 'INCIDENTES') $from[] = ['Name' => 'i', 'Entity' => 'INCIDENTES', 'Type' => 0];
    $q = ['Version' => 2,
        'From' => $from,
        'Select' => array_map($col, array_values($campos)),
        'Where' => [['Condition' => ['Comparison' => ['ComparisonKind' => 2,
            'Left' => ['Column' => ['Expression' => ['SourceRef' => ['Source' => $ent === 'INCIDENTES' ? 't' : 'i']], 'Property' => 'DAT_PRIMEIRA_OBS']],
            'Right' => ['Literal' => ['Value' => "datetime'{$desde}T00:00:00'"]]]]]]];
    $corpo = ['version' => '1.0.0', 'cancelQueries' => [], 'modelId' => $modelo,
        'queries' => [['QueryId' => '', 'Query' => ['Commands' => [['SemanticQueryDataShapeCommand' => [
            'Query' => $q,
            'Binding' => ['Primary' => ['Groupings' => [['Projections' => range(0, count($campos) - 1)]]],
                'DataReduction' => ['DataVolume' => 3, 'Primary' => ['Window' => ['Count' => 30000]]], 'Version' => 1],
        ]]]]]]];
    $resp = pbi_req("$api/public/reports/querydata?synchronous=true", $chave, $corpo);
    $res = $resp['results'][0]['result']['data'] ?? null;
    if (!$res || isset($res['dsr']['DataShapes'][0]['odata.error'])) {
        throw new RuntimeException("consulta a $ent recusada pelo Power BI (o painel pode ter mudado)");
    }
    return pbi_decodificar($res['dsr']);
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
