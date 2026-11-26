# Campanha de saída + tabulação + upload de planilha

Módulo `campaign_out` customizado Callsell:

- Upload de planilha (XLSX/CSV) com wizard prático
- Deduplicação de telefone na carga
- Tabulação (`call_disposition`) no console do agente
- Campos de campanha: `retry_after_seconds`, `pause_if_no_available_agent`, AMD
- Script `campaign_agent_guard.php` (pausa/retoma campanha sem agente)

## Dependências

- Banco MySQL `call_center`
- Módulo `agent_console` (tabulação no painel) — ideal instalar também `webphone_webrtc/`
- Discador atualizado — instalar `dialer/` depois deste pacote

## Instalação

```bash
cd /usr/src/callsell-modulos/campaign_out
chmod +x install.sh
./install.sh
```

O instalador:

1. Backup do módulo atual
2. Copia `modules/campaign_out`
3. Garante `tmp/uploads` gravável
4. Sugere cron do agent guard

## Cron recomendado

```cron
* * * * * /usr/bin/php /var/www/html/modules/campaign_out/bin/campaign_agent_guard.php >/dev/null 2>&1
```

## Depois de instalar

1. Call Center → Outgoing Campaigns
2. Crie/edite campanha e use **Load Contacts** (Spreadsheet)
3. No Agent Console, classifique a ligação (tabulação)
4. Instale `../dialer` para o autodial respeitar retry/pausa

## Estrutura

```
campaign_out/
├── install.sh
├── VERSION
├── README.md
└── modules/campaign_out/
    ├── uploaders/Spreadsheet/   # wizard de planilha
    ├── uploaders/CSV/
    ├── libs/paloSantoCallDisposition.class.php
    ├── bin/campaign_agent_guard.php
    └── IMPLEMENTACAO_MELHORIAS_CAMPANHA.md
```
