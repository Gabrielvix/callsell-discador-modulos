-- ACL de visibilidade do Call Monitoring / gravações / CDR
-- Banco: asterisk (Issabel 5)

CREATE TABLE IF NOT EXISTS pymecall_panel_acl (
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
