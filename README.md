# Painel de Incidentes E&P (ANP)

Painel web com os incidentes de Exploração e Produção comunicados à ANP.
Os dados são baixados automaticamente dos Dados Abertos da ANP, 4 vezes por dia.
Como o CSV dos Dados Abertos é publicado com atraso, os incidentes recentes que ainda não estão
nele são buscados no painel Power BI público da ANP e aparecem como **preliminar**.

## Arquivos

| Arquivo | Para que serve |
|---|---|
| `index.php` | Pede a senha e abre o painel |
| `auth.php` | Controle de acesso (guarda só o *hash* da senha) |
| `painel.html` | O painel (não abre direto pelo navegador) |
| `atualizar.php` | Baixa os CSVs da ANP e os incidentes recentes do Power BI da ANP (rodado pelo Cron Job) |
| `dados.php` | Entrega os dados ao painel, só para quem entrou com a senha |
| `dados/classificacao.json` | Tipo e Grupo econômico dos registros já classificados |
| `.htaccess` | Compactação e proteção de arquivos internos |

Os dados baixados ficam em `painel-dados/`, **fora** do `public_html`, para que um novo
deploy do GitHub não os apague.

## Acesso com senha

O site só abre com a senha definida em `auth.php` (o arquivo guarda apenas o *hash*, não a senha).
O acesso fica liberado por 7 dias no mesmo navegador; o botão **Sair** encerra antes.
Para trocar a senha, gere um novo hash com
`php -r 'echo password_hash("NOVA_SENHA", PASSWORD_DEFAULT);'` e substitua `SENHA_HASH` em `auth.php`.
Mantenha o repositório **privado**.

## Publicar na Hostinger via GitHub

1. **GitHub** – crie um repositório (pode ser privado) e envie estes arquivos para a branch `main`.
2. **Hostinger** – hPanel → Sites → Painel do site → Avançado → **GIT** → *Continue with GitHub*.
   Autorize o app da Hostinger só para este repositório, escolha a branch `main`,
   deixe o diretório `public_html` e clique em **Deploy**.
   Se o site for novo, apague antes o `default.php` que a Hostinger cria no `public_html`.
3. **Chave** – no GitHub, edite `atualizar.php` e troque `troque-esta-chave` por uma senha sua.
   O deploy automático leva a mudança para o site.
4. **Primeira carga** – abra `https://SEUDOMINIO/atualizar.php?chave=SUA_CHAVE`.
   Devem aparecer seis linhas `[OK]` (cinco CSVs e o Power BI). Depois abra `https://SEUDOMINIO` e entre com a senha do painel.
5. **Cron Job (4x por dia)** – hPanel → Avançado → Cron Jobs → tipo **PHP**:
   - Comando: `/home/uXXXXXXXX/domains/SEUDOMINIO/public_html/atualizar.php`
     (o caminho completo aparece no Gerenciador de Arquivos)
   - Minuto `0`, Hora `3,9,15,21`, demais `*`
     (o cron da Hostinger usa UTC: equivale a 0h, 6h, 12h e 18h de Brasília)
   - Use **Ver saída** para conferir cada execução.

## Atualizar o painel depois

Edite os arquivos no GitHub (ou faça `git push`). A Hostinger publica sozinha em seguida.
Os dados da ANP não são afetados.

## Power BI da ANP (registros preliminares)

- O `atualizar.php` consulta o painel público da ANP (`PBI_LINK`) e pega os incidentes dos últimos
  `PBI_DIAS` dias (90). Os que ainda não estão no `incidentes.csv` são gravados em `painel-dados/incidentes-bi.csv`.
- Só são buscados os campos que já são públicos no CSV (número, empresa, CNPJ, instalação, data,
  feridos graves, fatalidades e descrição).
- Quando o incidente chega ao CSV oficial, ele sai do arquivo do Power BI e passa a vir do CSV.
- A consulta usa a mesma API que o navegador usa para abrir o painel. Ela não é oficial: se a ANP
  republicar o painel, o link muda. Basta trocar `PBI_LINK` no `atualizar.php` pelo novo link.
  Se o Power BI falhar, o painel continua com o CSV e mostra um aviso.

## Observações

- O script só troca um arquivo quando o conteúdo muda e mantém a versão anterior se a ANP estiver fora do ar.
- O painel confere novidades a cada 30 minutos e mostra o aviso “Há dados novos”.
- O painel mostra um aviso quando algum download falhou ou quando o Cron Job não roda há mais de 1 dia.
- A descrição de cada incidente é exibida completa, como publicada pela ANP.
- “Tipo” e “Grupo econômico” não são campos oficiais da ANP: registros novos são classificados por palavras-chave.
