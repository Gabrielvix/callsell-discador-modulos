-- Callsell — schema call_center para campanha de saída / tabulação
-- Banco: call_center
-- Idempotente: CREATE IF NOT EXISTS + seeds INSERT IGNORE.
-- Colunas novas em campaign/calls/call_entry são aplicadas pelo install.sh
-- (MySQL antigo não tem ADD COLUMN IF NOT EXISTS).

CREATE TABLE IF NOT EXISTS `call_disposition` (
    `code` VARCHAR(32) NOT NULL,
    `label_pt` VARCHAR(128) NOT NULL,
    `retry_allowed` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    `retry_delay_hours` INT UNSIGNED NOT NULL DEFAULT 24,
    `add_to_dnc` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    `requires_note` TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
    `sort_order` INT UNSIGNED NOT NULL DEFAULT 0,
    `active` TINYINT(1) UNSIGNED NOT NULL DEFAULT 1,
    PRIMARY KEY (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `campaign_trunk` (
    `id_campaign` INT(10) UNSIGNED NOT NULL,
    `trunk` VARCHAR(255) NOT NULL,
    `orden` INT(10) UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id_campaign`, `trunk`),
    KEY `idx_campaign_orden` (`id_campaign`, `orden`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

INSERT IGNORE INTO `call_disposition`
    (`code`, `label_pt`, `retry_allowed`, `retry_delay_hours`, `add_to_dnc`, `requires_note`, `sort_order`, `active`)
VALUES
    ('INTERESTED',    'Cliente quer o produto',                 0,  0, 0, 0, 10, 1),
    ('QUALIFIED',     'Tem perfil para o produto',              0,  0, 0, 0, 20, 1),
    ('CLIENTE_VIVO',  'Cliente Vivo',                           0,  0, 0, 0, 25, 1),
    ('PROPOSAL_SENT', 'Proposta enviada',                       0,  0, 0, 0, 28, 1),
    ('SCHEDULED',     'Agendou horário',                        1, 24, 0, 1, 30, 1),
    ('CALLBACK',      'Ligar mais tarde',                       1,  4, 0, 0, 40, 1),
    ('VOICEMAIL',     'Caixa postal',                           1, 24, 0, 0, 50, 1),
    ('AMD_MACHINE',   'Caixa postal (detecção automática)',     1, 24, 0, 0, 55, 1),
    ('NO_INTEREST',   'Sem interesse',                          0,  0, 0, 0, 60, 1),
    ('NO_VIABILITY',  'Sem Viabilidade',                        0,  0, 0, 0, 65, 1),
    ('DNC',           'Pediu para não ligar mais',              0,  0, 1, 0, 70, 1),
    ('WRONG_NUMBER',  'Número errado',                          0,  0, 0, 0, 80, 1),
    ('INVALID_PHONE', 'Telefone inválido',                      0,  0, 0, 0, 85, 1),
    ('BUSY',          'Ocupado / retornar depois',              1,  2, 0, 0, 90, 1);
