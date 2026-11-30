# callsell-discador-modulos

Pacote dos ajustes Issabel 5 Callsell para replicar em outros servidores via Git.

## Instalação modular (recomendado)

Cada pasta é **independente**. Instale só o que o cliente vai usar — evita mexer em discador/webphone/painel sem necessidade.

| Pasta | Quando instalar | Cuidados |
|--------|------------------|----------|
| [`user_permissions/`](user_permissions/) | Precisa filtrar ramais/filas/CDR por usuário | Patches em `monitoring` e `cdrreport` |
| [`call_monitoring/`](call_monitoring/) | Painel operador + ChanSpy | Inclui plugin de visibilidade + dialplan `#777/#770` |
| [`campaign_out/`](campaign_out/) | Campanha saída, tabulação, upload planilha | Schema MySQL idempotente; cron/AMD são **opt-in** |
| [`reciclar/`](reciclar/) | App de reciclagem por status/tabulação | Depende de `campaign_out`; só copia `/reciclar` |
| [`dialer/`](dialer/) | Autodial com retry/pausa sem agente | Preserva `dialerd.conf`; reinicia discador |
| [`webphone_webrtc/`](webphone_webrtc/) | Softphone + planilha + tabulação no Agent Console | Sem integração Vivo; exige HTTPS + WSS |

### Exemplos

```bash
cd /usr/src
git clone git@github.com:Gabrielvix/callsell-discador-modulos.git
cd callsell-discador-modulos

# Só campanha + tabulação + planilha (+ cron do guard)
cd campaign_out && ./install.sh --with-cron

# App Reciclar (ícone na lista de campanhas)
cd ../reciclar && ./install.sh

# Discador (depende das colunas da campanha — instale campaign_out antes)
cd ../dialer && ./install.sh

# Webphone no painel do agente
cd ../webphone_webrtc && ./install.sh

# Painel de monitoramento
cd ../call_monitoring && ./install.sh
```

Extras opcionais do `campaign_out`:

```bash
./install.sh                  # módulo + schema (não mexe cron/dialplan)
./install.sh --with-cron      # + agent guard no crontab
./install.sh --with-amd       # + contexto Asterisk [campaign-amd]
./install.sh --all-extras     # cron + amd
./install.sh --skip-schema    # só arquivos (PHP ainda migra ao abrir)
```

## Instalação completa (opcional)

Só para servidor espelho / lab. **Pede confirmação** e ainda assim permite filtrar:

```bash
./install-all.sh                              # pergunta antes
./install-all.sh --yes --only campaign_out,dialer --with-cron
./install-all.sh --yes --with-cron --with-amd # tudo + extras
```

## Ordem sugerida (se for usar o conjunto callcenter)

1. `campaign_out` (schema)
2. `reciclar` (se for reciclar por tabulação)
3. `dialer`
4. `webphone_webrtc` (console + tabulação + softphone)
5. `user_permissions` e/ou `call_monitoring` (se precisar painel/ACL)

## Segurança / não quebrar produção

- Todo `install.sh` gera backup em `/var/backups/callsell-*`
- Schema MySQL só **ADD** colunas/tabelas se faltarem (não dropa dados)
- Cron só é criado se ainda não existir entrada do guard
- AMD só entra com `--with-amd` e **não sobrescreve** `[campaign-amd]` custom do cliente
- `dialer` **não sobrescreve** `dialerd.conf` existente
- `install-all.sh` não é obrigatório

## Origem neste servidor

Snapshot de `/var/www/html/modules/{control_panel,campaign_out,agent_console}`, plugin `panel_visibility` e `/opt/issabel/dialer`.
