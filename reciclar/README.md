# Reciclar (tabulação / reciclagem de campanhas de saída)

> Módulo **independente**: instale só se o cliente for usar. Não depende de `install-all.sh`.

App web em `/reciclar` usado pelo ícone **Reciclar** na lista de campanhas de saída (`campaign_out`).

Permite:

- Dashboard da campanha (status das chamadas)
- Reciclar contatos por status / tabulação
- Listagem filtrada
- Histórico / métricas por dia da semana e disposições

## Dependência

- `campaign_out` (usa `paloSantoCallDisposition.class.php`)
- Login Issabel (protege por sessão)
- MySQL `call_center` via `mysqlrootpwd` em `/etc/issabel.conf`

## Instalação

```bash
# 1) campanha/tabulação primeiro
cd /usr/src/callsell-modulos/campaign_out
./install.sh

# 2) app de reciclagem
cd ../reciclar
chmod +x install.sh
./install.sh
```

Não altera dialer, dialplan nem outros módulos — só copia `/var/www/html/reciclar`.

## Uso

Na lista de Outgoing Campaigns, clique no ícone de reciclagem, ou:

`/reciclar/index.php?id_campaign=<ID>&recycle=yes`

## Estrutura

```
reciclar/
├── install.sh
├── README.md
├── VERSION
└── www/                 # → /var/www/html/reciclar
    ├── index.php
    ├── listagem.php
    ├── historico.php
    └── include/conexao.php
```
