SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS admins (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    username VARCHAR(100) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_admins_username (username)
) ENGINE=InnoDB
  DEFAULT CHARACTER SET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS buckets (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(100) NOT NULL,
    is_required TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_buckets_name (name)
) ENGINE=InnoDB
  DEFAULT CHARACTER SET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS folders (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    bucket_id INT UNSIGNED NOT NULL,
    name VARCHAR(190) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_folders_bucket_name (bucket_id, name),
    CONSTRAINT fk_folders_bucket
        FOREIGN KEY (bucket_id) REFERENCES buckets (id)
        ON DELETE CASCADE
) ENGINE=InnoDB
  DEFAULT CHARACTER SET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS files (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    bucket_id INT UNSIGNED NOT NULL,
    folder_id INT UNSIGNED NULL,
    original_name VARCHAR(255) NOT NULL,
    stored_name VARCHAR(191) NOT NULL,
    mime_type VARCHAR(127) NOT NULL,
    extension VARCHAR(10) NOT NULL,
    size_bytes BIGINT UNSIGNED NOT NULL,
    uploaded_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_files_stored_name (stored_name),
    KEY idx_files_original_name (original_name(191)),
    KEY idx_files_bucket_uploaded (bucket_id, uploaded_at),
    KEY idx_files_folder_id (folder_id),
    CONSTRAINT fk_files_bucket
        FOREIGN KEY (bucket_id) REFERENCES buckets (id)
        ON DELETE CASCADE,
    CONSTRAINT fk_files_folder
        FOREIGN KEY (folder_id) REFERENCES folders (id)
        ON DELETE SET NULL
) ENGINE=InnoDB
  DEFAULT CHARACTER SET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;

INSERT INTO buckets (name, is_required)
VALUES
    ('bucket-akademik', 1),
    ('bucket-dosen', 1),
    ('bucket-materi', 1),
    ('bucket-administrasi', 1),
    ('bucket-arsip', 1)
ON DUPLICATE KEY UPDATE is_required = 1;
