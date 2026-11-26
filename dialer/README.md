> Módulo **independente**: instale só se o cliente for usar. Não depende de `install-all.sh`.

# Ajustes do discador (Callsell)

Fontes PHP do discador Issabel Call Center em `/opt/issabel/dialer`, com suporte a:

- `retry_after_seconds` — intervalo entre retentativas
- `pause_if_no_available_agent` — não discar sem agente disponível
- Integração com campanhas/AMD e fluxo atualizado de `CampaignProcess` / `SQLWorkerProcess`

## Dependências

- Instalar **antes** o pacote `campaign_out/` (colunas e UI da campanha)
- Serviço do dialer ativo no servidor

## Instalação

```bash
cd /usr/src/callsell-modulos/dialer
chmod +x install.sh
./install.sh
```

O instalador:

1. Backup de `/opt/issabel/dialer`
2. Copia as fontes PHP (e binário `dialerd` se presente no pacote)
3. **Preserva** `dialerd.conf` local (não sobrescreve senha/host)
4. Reinicia o discador se houver serviço conhecido

## Reinício manual

```bash
# conforme o servidor:
systemctl restart issabel-callcenter 2>/dev/null || \
service dialerd restart 2>/dev/null || \
( kill "$(cat /opt/issabel/dialer/dialerd.pid 2>/dev/null)" 2>/dev/null; /opt/issabel/dialer/dialerd )
```

## Arquivos principais alterados

- `CampaignProcess.class.php`
- `SQLWorkerProcess.class.php`
- `AMIEventProcess.class.php` / `AMIClientConn.class.php`
- `Llamada.class.php`

## Atenção

- `dialerd.conf.example` traz o template; o install **não** sobrescreve o conf de produção.
- Sempre teste em horário de baixo volume após atualizar o dialer.
