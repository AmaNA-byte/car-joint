-- Admin asks the website maker to add a model/version (specs, photos, 3D model) to the catalogue.
CREATE TABLE IF NOT EXISTS catalogue_requests (
    request_id  INT(11) NOT NULL AUTO_INCREMENT,
    user_id     INT(11) NULL,
    brand       VARCHAR(80)  NOT NULL,
    model       VARCHAR(100) NOT NULL,
    version     VARCHAR(150) NOT NULL DEFAULT '',
    year        SMALLINT     NULL,
    notes       TEXT         NULL,
    status      ENUM('sent','added') NOT NULL DEFAULT 'sent',
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME     NULL,
    PRIMARY KEY (request_id),
    KEY idx_status (status),
    CONSTRAINT fk_catreq_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
