# Webphone WebRTC no painel do Call Center (Agent Console)

> Módulo **independente**: instale só se o cliente for usar. Não depende de `install-all.sh`.

Entrega o **Agent Console** com:

- Softphone WebRTC (JsSIP) embutido (drawer/FAB)
- Dados do contato vindos da **planilha/campanha** (informações + formulário)
- **Tabulação** vinculada ao atendimento da chamada (`getdispositions` / `savedisposition`)
- Busca de contato por telefone

**Não inclui** integração Vivo Vendas / viabilidade (removida deste pacote para outros clientes).

## Dependências recomendadas

| Necessidade | Instale também |
|-------------|----------------|
| Schema/tabulação no banco | `../campaign_out` |
| Reciclar por status/tabulação | `../reciclar` |
| Autodial retry/pausa | `../dialer` |

## Requisitos

- HTTPS no Issabel
- Asterisk PJSIP + WebSocket (`wss`)
- Ramal do agente com secret PJSIP válido

## Instalação

```bash
cd /usr/src/callsell-modulos/campaign_out && ./install.sh   # tabulação/schema
cd ../webphone_webrtc
chmod +x install.sh
./install.sh
```

Substitui somente `modules/agent_console` (com pasta `webphone/`).  
Não altera dialer, `campaign_out` nem `/reciclar`.

## Uso

1. Call Center → Agent Console  
2. Login com agente/ramal  
3. Softphone na borda do painel  
4. Em chamada: dados da planilha + classificação (tabulação)

## Rebuild do frontend (opcional)

```bash
cd src
npm install && npm run build
# copie build/ → modules/agent_console/webphone/ e rode install.sh
```

## Estrutura

```
webphone_webrtc/
├── install.sh
├── modules/agent_console/   # console + webphone + tabulação
└── src/                     # fonte React (sem node_modules)
```
