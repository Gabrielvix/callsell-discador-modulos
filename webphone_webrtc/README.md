> Módulo **independente**: instale só se o cliente for usar. Não depende de `install-all.sh`.

# Webphone WebRTC no painel do Call Center

Integra o softphone WebRTC (JsSIP) dentro do **Agent Console**:

- Drawer/FAB no painel do agente
- Config automática a partir do ramal PJSIP do login
- Build React pronto em `modules/agent_console/webphone/`
- Fonte React em `src/` (opcional, para rebuild)

## Requisitos

- HTTPS no Issabel (browser exige getUserMedia/WSS seguro)
- Asterisk com PJSIP + WebSocket (`wss`) habilitado
- Ramal do agente com secret PJSIP válido
- Ideal: `campaign_out` já instalado (tabulação no mesmo painel)

## Instalação

```bash
cd /usr/src/callsell-modulos/webphone_webrtc
chmod +x install.sh
./install.sh
```

O instalador substitui o módulo `agent_console` completo (com pasta `webphone/`).

## Uso

1. Call Center → Agent Console
2. Login com o agente/ramal
3. Abrir o ícone do telefone na borda do painel

## Rebuild do frontend (opcional)

```bash
cd /usr/src/callsell-modulos/webphone_webrtc/src
npm install
npm run build
# copie build/ para modules/agent_console/webphone/ e rode install.sh de novo
```

## Estrutura

```
webphone_webrtc/
├── install.sh
├── modules/agent_console/   # módulo + build webphone
└── src/                     # fonte React (sem node_modules)
```
