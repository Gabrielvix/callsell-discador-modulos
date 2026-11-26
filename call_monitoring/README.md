> Módulo **independente**: instale só se o cliente for usar. Não depende de `install-all.sh`.

# Call Monitoring (Issabel 5)

Instalador completo do painel **Call Monitoring** (`control_panel`) na versão Callsell atual, incluindo:

- Módulo web completo (UI, SSE, ChanSpy listen/whisper)
- Controle de acesso por usuário (ramais, filas e troncos)
- Plugin em **Usuários** para configurar a visibilidade
- Patches de ACL em **Calls Recordings** e **CDR Report**
- Tabela MySQL `pymecall_panel_acl`
- SQLite `control_panel_design.db` (layout das áreas + coluna `color`)
- Dialplan Asterisk `[assistencia]` (`#777` escuta / `#770` whisper)

Painel de referência: `index.php?menu=control_panel`

---

## Requisitos

- Issabel 5 (PHP + Asterisk)
- Acesso root
- Pacotes: `git`, `mysql`, `sqlite3`
- Banco MySQL `asterisk` (usuário do `amportal.conf`)

---

## Instalação

```bash
cd /usr/src
git clone <URL_DO_REPO> callsell-modulos
cd callsell-modulos/call_monitoring
chmod +x install.sh
./install.sh
```

O instalador:

1. Faz backup do que for substituir em `/var/backups/callsell-call-monitoring-AAAAMMDDHHMMSS/`
2. Copia `modules/control_panel`
3. Instala o plugin `userlist/plugins/panel_visibility`
4. Aplica patches ACL em `monitoring` e `cdrreport`
5. Cria/atualiza `asterisk.pymecall_panel_acl`
6. Garante `control_panel_design.db` (não sobrescreve layout existente; só adiciona `color` se faltar)
7. Injeta `include => assistencia` em `[from-internal-custom]` e o contexto de assistência em `/etc/asterisk/extensions_custom.conf`
8. Registra o menu **Call Monitoring** (ACL administrator/supervisor)
9. Recarrega o dialplan (`asterisk -rx "dialplan reload"`)

---

## Depois de instalar

### 1. Acessar o painel

**PBX → Call Monitoring**

### 2. Liberar visibilidade por usuário

**System → Users → (editar usuário)**  
Seção **Visibilidade do painel e relatórios**: marque ramais, filas e troncos.

Regras:

| Tipo de usuário | Comportamento |
|-----------------|---------------|
| `admin` / grupo administrator / privilege `viewany` | Vê tudo |
| Usuário com ACL configurada | Vê apenas o que foi marcado |
| Usuário sem ACL e com ramal próprio | Vê só o próprio ramal |
| Usuário sem ACL e sem ramal | Sem acesso aos recursos filtrados |

A mesma ACL filtra **Call Monitoring**, **Calls Recordings** e **CDR Report**.

### 3. Testar assistência telefônica

Do ramal do supervisor (interno Issabel):

- Escuta: discar `#777` + ramal (ex.: `#777203`)
- Whisper/suporte: discar `#770` + ramal (ex.: `#770203`)

---

## Estrutura do pacote

```
call_monitoring/
├── install.sh
├── menu.xml
├── VERSION
├── README.md
├── modules/control_panel/          # módulo completo
├── plugins/panel_visibility/       # plugin Usuários
├── patches/
│   ├── monitoring/                 # index + lib ACL
│   └── cdrreport/                  # index ACL
└── setup/
    ├── sql/pymecall_panel_acl.sql
    ├── dialplan/assistencia.conf
    └── db/control_panel_design.db
```

---

## Banco de dados

### MySQL (`asterisk.pymecall_panel_acl`)

```sql
CREATE TABLE pymecall_panel_acl (
  id INT(11) NOT NULL AUTO_INCREMENT,
  user VARCHAR(255) NOT NULL,
  extension VARCHAR(40) DEFAULT NULL,
  queue VARCHAR(40) DEFAULT NULL,
  trunk VARCHAR(80) DEFAULT NULL,
  PRIMARY KEY (id),
  KEY idx_user (user),
  KEY idx_extension (extension),
  KEY idx_queue (queue),
  KEY idx_trunk (trunk)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
```

Cada linha representa um recurso liberado (ramal **ou** fila **ou** tronco) para um usuário Issabel.

### SQLite (`/var/www/db/control_panel_design.db`)

Armazena áreas/painéis e posicionamento dos devices (`area`, `item_box`), incluindo a coluna `color`.

---

## Atualização

Basta clonar/atualizar o repo e rodar de novo:

```bash
cd /usr/src/modulos-issabel
git pull
cd call_monitoring
./install.sh
```

O layout das áreas já existente **não** é sobrescrito. O dialplan `[assistencia]` é reescrito de forma idempotente (bloco marcado).

---

## Desinstalação (manual)

Não há remoção automática do dialplan/ACL de dados. Para voltar atrás, use o backup gerado na instalação:

```bash
ls /var/backups/callsell-call-monitoring-*
```

---

## Notas

- O contexto `[assistencia]` fica em `extensions_custom.conf` e **não** remove outros contextos customizados (ex.: callcenter).
- Em servidores que já têm o include/contexto, o instalador atualiza o bloco sem duplicar.
- Mantenha permissões `asterisk:asterisk` nos arquivos sob `/var/www/html/modules`.
