-- Core release catalog. The installer binary remains on persistent storage.
-- Execute 0001 first for the users foreign keys.
CREATE TABLE IF NOT EXISTS desktop_releases (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    version VARCHAR(32) NOT NULL,
    version_major INT UNSIGNED NOT NULL,
    version_minor INT UNSIGNED NOT NULL,
    version_patch INT UNSIGNED NOT NULL,
    notes TEXT NULL,
    directory VARCHAR(255) NOT NULL,
    signature TEXT NOT NULL,
    sha256 CHAR(64) NOT NULL,
    size BIGINT UNSIGNED NOT NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'draft',
    uploaded_by BIGINT UNSIGNED NULL,
    published_by BIGINT UNSIGNED NULL,
    published_at TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP NULL DEFAULT NULL,
    updated_at TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY desktop_releases_version_unique (version),
    UNIQUE KEY desktop_releases_directory_unique (directory),
    KEY desktop_releases_status_index (status),
    KEY desktop_release_latest (status, version_major, version_minor, version_patch),
    CONSTRAINT desktop_releases_uploaded_by_foreign
        FOREIGN KEY (uploaded_by) REFERENCES users (id) ON DELETE SET NULL,
    CONSTRAINT desktop_releases_published_by_foreign
        FOREIGN KEY (published_by) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
