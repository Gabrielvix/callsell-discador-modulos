> Módulo **independente**: instale só se o cliente for usar. Não depende de `install-all.sh`.

# Permissões por usuário (ACL de painel/relatórios)

Controle de visibilidade por usuário Issabel:

- Plugin em **System → Users** (`panel_visibility`)
- Tabela MySQL `asterisk.pymecall_panel_acl`
- Patches ACL em **Calls Recordings** (`monitoring`) e **CDR Report**

Usuário vê apenas ramais, filas e troncos marcados na ACL (admin vê tudo).

> Também é instalado automaticamente por `call_monitoring/`. Use este pacote se quiser só a camada de permissões.

## Instalação

```bash
cd /usr/src/callsell-modulos/user_permissions
chmod +x install.sh
./install.sh
```

## Configuração

1. System → Users → editar usuário
2. Seção **Visibilidade do painel e relatórios**
3. Marque ramais / filas / troncos liberados

## Regras

| Tipo | Comportamento |
|------|----------------|
| admin / administrator / `viewany` | Vê tudo |
| Usuário com ACL | Só o marcado |
| Sem ACL + ramal próprio | Só o próprio ramal |
| Sem ACL e sem ramal | Sem acesso filtrado |

## Estrutura

```
user_permissions/
├── install.sh
├── plugins/panel_visibility/
├── patches/monitoring/
├── patches/cdrreport/
└── setup/sql/pymecall_panel_acl.sql
```
