# Melhorias de campanha de saída

## Objetivo
- Evitar chamadas quase simultaneas para o mesmo contato.
- Garantir que campanha com autodial respeite disponibilidade de agente.
- Definir um roteiro operacional claro para IA e para testes.

## O que foi implementado
- Deduplicacao por telefone no carregamento CSV da campanha:
  - Se o numero ja existe na campanha, ele nao e inserido novamente.
  - Resultado: elimina principal causa de duas chamadas em paralelo para o mesmo contato por duplicidade de base.
- Campo novo na configuracao da campanha:
  - `Retry interval (seconds)` (`retry_after_seconds`), default 60.
  - `Auto-pause campaign without available agents` (`pause_if_no_available_agent`), default ligado.
- Script de protecao de campanha por disponibilidade de agente:
  - Arquivo: `modules/campaign_out/bin/campaign_agent_guard.php`
  - Regras:
    - Campanha ativa + sem agente disponivel na fila -> pausa campanha (`estatus = I`) e marca `auto_paused_no_agent = 1`.
    - Campanha pausada automaticamente + agente disponivel novamente -> reativa campanha (`estatus = A`) e limpa `auto_paused_no_agent = 0`.
- Migracoes automaticas de schema no carregamento do modulo:
  - `campaign.retry_after_seconds`
  - `campaign.pause_if_no_available_agent`
  - `campaign.auto_paused_no_agent`

## Passos para IA seguir e nao se perder
1. Confirmar estado atual:
   - Modulo de campanha carrega sem erro.
   - Colunas novas existem na tabela `campaign`.
2. Validar fluxo de cadastro:
   - Criar campanha nova e verificar persistencia dos novos campos.
3. Validar fluxo de importacao:
   - Subir CSV com numeros repetidos.
   - Confirmar no retorno que houve contatos "duplicates skipped".
4. Validar protecao por agente:
   - Executar script guard manualmente.
   - Confirmar pausa/retomada conforme disponibilidade na fila.
5. Fechar com teste integrado:
   - Rodar campanha real com agente online/offline e observar comportamento.

## Configuracao recomendada (cron)
Adicionar no crontab para avaliar campanhas a cada minuto:

`* * * * * /usr/bin/php /var/www/html/modules/campaign_out/bin/campaign_agent_guard.php >/dev/null 2>&1`

## Plano de testes

### Teste 1 - Duplicidade de contato
- Pre-condicao: campanha vazia.
- Acao: importar CSV com o mesmo telefone em 2 ou mais linhas.
- Esperado:
  - apenas 1 registro por telefone na tabela `calls` para a campanha;
  - mensagem de processamento mostra quantos duplicados foram ignorados.

### Teste 2 - Retentativa com intervalo configurado
- Pre-condicao: campanha com `retry_after_seconds` configurado (ex.: 90).
- Acao: deixar a campanha tentar contato sem sucesso.
- Esperado:
  - parametro salvo no banco para o dialer consumir;
  - sem novas entradas duplicadas de contato na campanha.
- Observacao:
  - o consumo exato do intervalo depende do dialer/ECCP em execucao no servidor.

### Teste 3 - Pausa automatica sem agente
- Pre-condicao: campanha ativa com `pause_if_no_available_agent = 1`.
- Acao:
  - remover agentes disponiveis da fila (logout no agent console/ramal indisponivel);
  - executar `campaign_agent_guard.php`.
- Esperado:
  - campanha muda para `I`;
  - `auto_paused_no_agent = 1`.

### Teste 4 - Retomada automatica com agente
- Pre-condicao: campanha pausada automaticamente.
- Acao:
  - colocar ao menos um agente disponivel na fila;
  - executar `campaign_agent_guard.php`.
- Esperado:
  - campanha volta para `A`;
  - `auto_paused_no_agent = 0`.

### Teste 5 - Nao sobrescrever pausa manual
- Pre-condicao: campanha pausada manualmente (`estatus = I`) e `auto_paused_no_agent = 0`.
- Acao: executar `campaign_agent_guard.php` com agente disponivel.
- Esperado:
  - campanha permanece pausada (sem reativacao indevida).

## Pontos de atencao
- O mecanismo de pausa automatica depende da leitura de disponibilidade da fila via comando Asterisk.
- O dialer (`CampaignProcess.class.php`) agora respeita `retry_after_seconds` na selecao de contatos e `pause_if_no_available_agent` para nao discar com agente ocupado (modo preditivo conservador).
- Com multiplos troncos, o `AMIEventProcess` deduplica por telefone+campanha, nao apenas por dialstring.
