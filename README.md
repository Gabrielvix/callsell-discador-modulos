# callsell-discador-modulos


Pacote dos ajustes deste servidor para replicar em outros Issabel 5 via Git.

Cada pasta tem **instalador e README próprios**. Em um servidor novo, clone e rode na ordem abaixo.

## Ordem recomendada

| # | Pasta | O que entrega |
|---|--------|----------------|
| 1 | [`user_permissions/`](user_permissions/) | ACL por usuário (ramais/filas/troncos) + patches em Recordings/CDR |
| 2 | [`call_monitoring/`](call_monitoring/) | Painel Call Monitoring + plugin de visibilidade + ChanSpy |
| 3 | [`campaign_out/`](campaign_out/) | Campanha de saída, tabulação, upload de planilha, agent guard |
| 4 | [`dialer/`](dialer/) | Ajustes do discador (`retry_after`, pause sem agente, etc.) |
| 5 | [`webphone_webrtc/`](webphone_webrtc/) | Webphone WebRTC dentro do painel do agente |

## Instalação rápida (tudo)

```bash
cd /usr/src
git clone <URL_DO_REPO> callsell-modulos
cd callsell-modulos
chmod +x install-all.sh */install.sh
./install-all.sh
```

Ou módulo a módulo:

```bash
cd /usr/src/callsell-modulos/campaign_out && ./install.sh
```

## Origem neste servidor

Snapshot gerado a partir de:

- `/var/www/html/modules/control_panel`
- `/var/www/html/modules/campaign_out`
- `/var/www/html/modules/agent_console` (+ `webphone/`)
- `/var/www/html/modules/userlist/plugins/panel_visibility`
- `/opt/issabel/dialer` (fontes PHP customizadas)

## Notas

- Credenciais padrão Issabel (`asterisk`/`asterisk` em DSN e `dialerd.conf`) podem precisar de ajuste local.
- `campaign_out` e `dialer` devem ser instalados juntos para as melhorias de autodial.
- Após `dialer`, reinicie o serviço do discador.
- Após `webphone_webrtc`, o agente precisa de ramal PJSIP com secret válido e WSS/HTTPS.
