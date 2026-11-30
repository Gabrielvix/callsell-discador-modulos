# Campanha de saída + tabulação + upload de planilha

Módulo **independente** `campaign_out`. Não instala dialer nem webphone — faça isso à parte se precisar.

## O que inclui

- Upload de planilha (XLSX/CSV) com wizard
- Deduplicação de telefone na carga
- Tabulação (`call_disposition`)
- Campos: `retry_after_seconds`, `pause_if_no_available_agent`, AMD, roteamento
- Script `campaign_agent_guard.php`

## Instalação (só este módulo)

```bash
cd /usr/src/callsell-modulos/campaign_out
chmod +x install.sh
./install.sh                 # arquivos + schema MySQL (seguro)
./install.sh --with-cron     # + cron do agent guard (recomendado com autodial)
./install.sh --with-amd      # + dialplan genérico [campaign-amd]
./install.sh --all-extras    # cron + amd
```

### O que o install faz por padrão

1. Backup do módulo atual
2. Copia `modules/campaign_out` (preserva uploads se houver)
3. Aplica schema idempotente em `call_center`:
   - tabelas `call_disposition`, `campaign_trunk`
   - colunas em `campaign`, `calls`, `call_entry`

### O que NÃO faz (a menos que peça)

- Não cria cron (use `--with-cron`)
- Não altera `extensions_custom.conf` (use `--with-amd`)
- Não toca em `/opt/issabel/dialer`
- Não substitui `agent_console`

## Dependências opcionais

| Necessidade | Instale também |
|-------------|----------------|
| Reciclar contatos por status/tabulação | `../reciclar` |
| Autodial com retry/pausa | `../dialer` |
| Softphone + UI de tabulação no agente | `../webphone_webrtc` |

## AMD

Arquivo: `setup/dialplan/campaign_amd.conf`  
Com `--with-amd`, injeta bloco marcado `[campaign-amd]` sem apagar contextos AMD custom (ex.: `campaign-amd-vendas`).  
Na campanha, campo **Context** = `campaign-amd` (e áudio `custom/alo`).

## Estrutura

```
campaign_out/
├── install.sh
├── setup/sql/01_call_center_schema.sql
├── setup/dialplan/campaign_amd.conf
└── modules/campaign_out/
```
