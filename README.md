# Painel de Incidentes E&P (ANP)

Painel web com os incidentes de Exploração e Produção comunicados à ANP.
Os dados são baixados automaticamente dos Dados Abertos da ANP, 4 vezes por dia.

## Arquivos

| Arquivo | Para que serve |
|---|---|
| `index.html` | O painel |
| `atualizar.php` | Baixa os CSVs da ANP (rodado pelo Cron Job) |
| `dados.php` | Entrega ao painel os dados baixados |
| `dados/classificacao.json` | Tipo e Grupo econômico dos registros já classificados |
| `.htaccess` | Compactação e proteção de arquivos internos |

Os dados baixados ficam em `painel-dados/`, **fora** do `public_html`, para que um novo
deploy do GitHub não os apague.

## Publicar na Hostinger via GitHub

1. **GitHub** – crie um repositório (pode ser privado) e envie estes arquivos para a branch `main`.
2. **Hostinger** – hPanel → Sites → Painel do site → Avançado → **GIT** → *Continue with GitHub*.
   Autorize o app da Hostinger só para este repositório, escolha a branch `main`,
   deixe o diretório `public_html` e clique em **Deploy**.
   Se o site for novo, apague antes o `default.php` que a Hostinger cria no `public_html`.
3. **Chave** – no GitHub, edite `atualizar.php` e troque `troque-esta-chave` por uma senha sua.
   O deploy automático leva a mudança para o site.
4. **Primeira carga** – abra `https://SEUDOMINIO/atualizar.php?chave=SUA_CHAVE`.
   Devem aparecer cinco linhas `[OK]`. Depois abra `https://SEUDOMINIO`.
5. **Cron Job (4x por dia)** – hPanel → Avançado → Cron Jobs → tipo **PHP**:
   - Comando: `/home/uXXXXXXXX/domains/SEUDOMINIO/public_html/atualizar.php`
     (o caminho completo aparece no Gerenciador de Arquivos)
   - Minuto `0`, Hora `3,9,15,21`, demais `*`
     (o cron da Hostinger usa UTC: equivale a 0h, 6h, 12h e 18h de Brasília)
   - Use **Ver saída** para conferir cada execução.

## Atualizar o painel depois

Edite os arquivos no GitHub (ou faça `git push`). A Hostinger publica sozinha em seguida.
Os dados da ANP não são afetados.

## Observações

- O script só troca um arquivo quando o conteúdo muda e mantém a versão anterior se a ANP estiver fora do ar.
- O painel confere novidades a cada 30 minutos e mostra o aviso “Há dados novos”.
- A descrição de cada incidente é exibida completa, como publicada pela ANP.
- “Tipo” e “Grupo econômico” não são campos oficiais da ANP: registros novos são classificados por palavras-chave.
