<?php
/**
 * Controle de acesso do painel.
 * A senha não fica escrita aqui: só o "hash" dela. Para trocar a senha, gere um novo hash com
 *   php -r 'echo password_hash("NOVA_SENHA", PASSWORD_DEFAULT);'
 * e cole no lugar do valor abaixo.
 */
const SENHA_HASH = '$2y$10$jIWj3k7cOv97fo2Tc42Kb.Bo98q4TrVDtKZ3lgiXuHUiVmshBiTWC';
const SESSAO_DIAS = 7;

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === 'auth.php') { http_response_code(404); exit; }

function iniciar_sessao(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    ini_set('session.gc_maxlifetime', (string)(SESSAO_DIAS * 86400));
    session_name('painel_anp');
    session_set_cookie_params(['lifetime' => SESSAO_DIAS * 86400, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
    session_start();
}

function logado(): bool
{
    iniciar_sessao();
    return !empty($_SESSION['ok']) && ($_SESSION['ate'] ?? 0) > time();
}

/** Para páginas: mostra a tela de senha se não estiver logado. */
function exigir_login(): void
{
    iniciar_sessao();
    if (isset($_GET['sair'])) {
        $_SESSION = [];
        session_destroy();
        header('Location: ./');
        exit;
    }
    $erro = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['senha'])) {
        if (password_verify((string)$_POST['senha'], SENHA_HASH)) {
            session_regenerate_id(true);
            $_SESSION['ok'] = true;
            $_SESSION['ate'] = time() + SESSAO_DIAS * 86400;
            header('Location: ./');
            exit;
        }
        sleep(2); // atrasa tentativas repetidas
        $erro = 'Senha incorreta.';
    }
    if (logado()) return;
    header('Cache-Control: no-store');
    tela_login($erro);
    exit;
}

/** Para dados: responde 401 se não estiver logado. */
function exigir_login_api(): void
{
    if (logado()) return;
    http_response_code(401);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    exit('{"erro":"login"}');
}

function tela_login(string $erro): void
{
    $e = htmlspecialchars($erro, ENT_QUOTES, 'UTF-8');
    echo <<<HTML
<!DOCTYPE html>
<html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Acesso – Incidentes ANP</title>
<link href="https://fonts.googleapis.com/css2?family=Epilogue:wght@400;700;800&display=swap" rel="stylesheet">
<style>
*{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;background:#F0FAE8;font-family:'Epilogue','Segoe UI',Arial,sans-serif;color:#1C2B3A;padding:16px}
form{width:min(380px,100%);background:#fff;border:1px solid #d9e8cc;border-left:5px solid #7EE23C;border-radius:16px;padding:28px 24px}
h1{margin:0 0 4px;font-size:24px;font-weight:800;letter-spacing:-.02em}p{margin:0 0 18px;color:#667766;font-size:14px}
label{display:block;font-size:12px;font-weight:700;color:#667766;margin-bottom:6px}
input{width:100%;height:46px;border:1.5px solid #cfe3bd;border-radius:10px;padding:0 12px;font:inherit;font-size:16px}
input:focus{outline:3px solid #7EE23C;outline-offset:1px}
button{margin-top:14px;width:100%;height:46px;border:0;border-radius:999px;background:#1A2E1A;color:#7EE23C;font:inherit;font-weight:800;font-size:16px;cursor:pointer}
.err{margin-top:12px;color:#E53935;font-weight:700;font-size:14px;min-height:1em}
</style></head><body>
<form method="post" autocomplete="off">
<h1>Incidentes de E&amp;P</h1><p>Acesso restrito. Digite a senha para ver o painel.</p>
<label for="senha">Senha</label><input id="senha" name="senha" type="password" required autofocus>
<button type="submit">Entrar</button><div class="err" role="alert">{$e}</div>
</form></body></html>
HTML;
}
