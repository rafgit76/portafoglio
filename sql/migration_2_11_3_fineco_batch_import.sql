CREATE TABLE IF NOT EXISTS pf_fineco_batch_imports (
  snapshot_date DATE NOT NULL,
  files_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  saved_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  response_json MEDIUMTEXT NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (snapshot_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
