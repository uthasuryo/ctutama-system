-- =====================================================================
--  PT Candaka Tiga Utama — Company Profile & Sistem Internal
--  Skema database MySQL / MariaDB
-- =====================================================================
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- Pengguna sistem internal (admin & investor)
CREATE TABLE IF NOT EXISTS users (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name            VARCHAR(120) NOT NULL,
  email           VARCHAR(160) NOT NULL UNIQUE,
  phone           VARCHAR(40)  NULL,
  password_hash   VARCHAR(255) NOT NULL,
  role            ENUM('admin','investor','staf') NOT NULL DEFAULT 'investor',
  totp_secret     VARCHAR(64)  NULL,
  totp_enabled_at DATETIME     NULL,
  totp_last_step  BIGINT       NULL,
  totp_recovery   TEXT         NULL,
  is_active       TINYINT(1) NOT NULL DEFAULT 1,
  last_login_at   DATETIME NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME NULL ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Dokumen legal perusahaan (akta, NIB, NPWP, SBU, dll.)
CREATE TABLE IF NOT EXISTS legal_documents (
  id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  title               VARCHAR(200) NOT NULL,
  category            VARCHAR(60)  NOT NULL,
  doc_number          VARCHAR(120) NULL,
  issuer              VARCHAR(160) NULL,
  issued_date         DATE NULL,
  expiry_date         DATE NULL,
  notes               TEXT NULL,
  visible_to_investor TINYINT(1) NOT NULL DEFAULT 0,
  file_path           VARCHAR(255) NOT NULL,
  original_name       VARCHAR(255) NOT NULL,
  mime_type           VARCHAR(100) NOT NULL,
  file_size           INT UNSIGNED NOT NULL,
  uploaded_by         INT UNSIGNED NULL,
  created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_legal_category (category),
  INDEX idx_legal_expiry (expiry_date),
  CONSTRAINT fk_legal_user FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Proyek yang dijalankan per divisi
CREATE TABLE IF NOT EXISTS projects (
  id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code            VARCHAR(40)  NULL,
  name            VARCHAR(200) NOT NULL,
  division        ENUM('konstruksi','pengadaan','it') NOT NULL,
  client          VARCHAR(200) NULL,
  location        VARCHAR(200) NULL,
  contract_number VARCHAR(120) NULL,
  contract_value  DECIMAL(18,2) NULL,
  start_date      DATE NULL,
  end_date        DATE NULL,
  is_history      TINYINT(1) NOT NULL DEFAULT 0,
  status          ENUM('peluang','persiapan','berjalan','selesai','tertunda','batal') NOT NULL DEFAULT 'berjalan',
  progress        TINYINT UNSIGNED NOT NULL DEFAULT 0,
  summary         VARCHAR(300) NULL,
  description     TEXT NULL,
  is_public       TINYINT(1) NOT NULL DEFAULT 0,
  costs_visible_to_investor TINYINT(1) NOT NULL DEFAULT 0,
  cover_image     VARCHAR(255) NULL,
  created_by      INT UNSIGNED NULL,
  created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_proj_division (division),
  INDEX idx_proj_status (status),
  INDEX idx_proj_public (is_public),
  CONSTRAINT fk_proj_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Dokumen milik proyek (kontrak, SPK, BAST, invoice, foto, dll.)
CREATE TABLE IF NOT EXISTS project_documents (
  id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  project_id          INT UNSIGNED NOT NULL,
  album_id            INT UNSIGNED NULL,
  title               VARCHAR(200) NOT NULL,
  doc_type            VARCHAR(100) NOT NULL,
  doc_date            DATE NULL,
  notes               VARCHAR(300) NULL,
  visible_to_investor TINYINT(1) NOT NULL DEFAULT 1,
  file_path           VARCHAR(255) NOT NULL,
  original_name       VARCHAR(255) NOT NULL,
  mime_type           VARCHAR(100) NOT NULL,
  file_size           INT UNSIGNED NOT NULL,
  uploaded_by         INT UNSIGNED NULL,
  created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_pdoc_project (project_id),
  INDEX idx_pdoc_album (album_id),
  CONSTRAINT fk_pdoc_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_pdoc_user FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Hak akses investor ke proyek tertentu
CREATE TABLE IF NOT EXISTS project_investors (
  project_id  INT UNSIGNED NOT NULL,
  user_id     INT UNSIGNED NOT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (project_id, user_id),
  CONSTRAINT fk_pi_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_pi_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pesan dari formulir kontak website
CREATE TABLE IF NOT EXISTS contact_messages (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(120) NOT NULL,
  email       VARCHAR(160) NOT NULL,
  phone       VARCHAR(40)  NULL,
  company     VARCHAR(160) NULL,
  division    VARCHAR(20)  NULL,
  message     TEXT NOT NULL,
  ip_address  VARCHAR(45)  NULL,
  is_read     TINYINT(1) NOT NULL DEFAULT 0,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_msg_read (is_read)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Catatan aktivitas (unggah/hapus dokumen, login, dll.)
CREATE TABLE IF NOT EXISTS activity_log (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id     INT UNSIGNED NULL,
  action      VARCHAR(60)  NOT NULL,
  detail      VARCHAR(300) NULL,
  ip_address  VARCHAR(45)  NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_log_created (created_at),
  CONSTRAINT fk_log_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Perhitungan margin & net profit per proyek (satu perhitungan aktif per proyek)
CREATE TABLE IF NOT EXISTS project_calculations (
  project_id      INT UNSIGNED PRIMARY KEY,
  tax_year        SMALLINT UNSIGNED NOT NULL,
  inputs          TEXT NOT NULL,
  net_sales       DECIMAL(18,2) NOT NULL DEFAULT 0,
  total_cost      DECIMAL(18,2) NOT NULL DEFAULT 0,
  gross_profit    DECIMAL(18,2) NOT NULL DEFAULT 0,
  ebt             DECIMAL(18,2) NOT NULL DEFAULT 0,
  pph             DECIMAL(18,2) NOT NULL DEFAULT 0,
  net_profit      DECIMAL(18,2) NOT NULL DEFAULT 0,
  net_margin      DECIMAL(9,4)  NULL,
  withholding     DECIMAL(18,2) NOT NULL DEFAULT 0,
  ppn_out         DECIMAL(18,2) NOT NULL DEFAULT 0,
  ppn_in          DECIMAL(18,2) NOT NULL DEFAULT 0,
  ppn_by_client   TINYINT(1) NOT NULL DEFAULT 0,
  is_final        TINYINT(1) NOT NULL DEFAULT 0,
  updated_by      INT UNSIGNED NULL,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_calc_year (tax_year),
  CONSTRAINT fk_calc_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_calc_user FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Data pajak tahunan di luar proyek (untuk kalkulator PPh Badan tahunan)
CREATE TABLE IF NOT EXISTS annual_tax_inputs (
  tax_year        SMALLINT UNSIGNED PRIMARY KEY,
  inputs          TEXT NOT NULL,
  updated_by      INT UNSIGNED NULL,
  updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_annual_user FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pembatasan percobaan (login gagal, spam formulir kontak). Disimpan sebagai hash, dibersihkan otomatis.
CREATE TABLE IF NOT EXISTS security_events (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  kind        VARCHAR(30) NOT NULL,
  subject     CHAR(64) NOT NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_sec_lookup (kind, subject, created_at),
  INDEX idx_sec_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Catatan file gambar yang sudah dikompres (agar tidak diproses ulang) dan penghematannya
CREATE TABLE IF NOT EXISTS media_optimized (
  file_path    VARCHAR(255) PRIMARY KEY,
  kind         VARCHAR(20)  NOT NULL,
  before_size  INT UNSIGNED NOT NULL,
  after_size   INT UNSIGNED NOT NULL,
  created_at   DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Album foto proyek (visibilitas investor diatur per album)
CREATE TABLE IF NOT EXISTS project_albums (
  id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  project_id          INT UNSIGNED NOT NULL,
  name                VARCHAR(150) NOT NULL,
  album_date          DATE NULL,
  visible_to_investor TINYINT(1) NOT NULL DEFAULT 1,
  created_by          INT UNSIGNED NULL,
  created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_album_project (project_id),
  CONSTRAINT fk_album_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_album_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Penyesuaian checklist dokumen per proyek: item tambahan (custom) dan item yang tidak diperlukan (skip)
CREATE TABLE IF NOT EXISTS project_checklist (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  project_id  INT UNSIGNED NOT NULL,
  doc_type    VARCHAR(100) NOT NULL,
  kind        ENUM('custom','skip') NOT NULL,
  stage       VARCHAR(20) NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_checklist (project_id, doc_type, kind),
  CONSTRAINT fk_checklist_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Biaya: bon pembelian per proyek (project_id terisi) dan pengeluaran operasional kantor (project_id NULL)
CREATE TABLE IF NOT EXISTS expenses (
  id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  project_id       INT UNSIGNED NULL,
  expense_date     DATE NOT NULL,
  category         VARCHAR(40)  NOT NULL,
  vendor           VARCHAR(150) NULL,
  description      VARCHAR(255) NULL,
  amount           DECIMAL(18,2) NOT NULL,
  has_tax_invoice  TINYINT(1) NOT NULL DEFAULT 0,
  ppn_amount       DECIMAL(18,2) NOT NULL DEFAULT 0,
  fund             VARCHAR(20)  NULL,
  file_path        VARCHAR(255) NULL,
  original_name    VARCHAR(255) NULL,
  mime_type        VARCHAR(100) NULL,
  file_size        INT UNSIGNED NULL,
  created_by       INT UNSIGNED NULL,
  created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_exp_project (project_id, expense_date),
  INDEX idx_exp_date (expense_date),
  CONSTRAINT fk_exp_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_exp_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Penawaran investasi per proyek (satu proyek satu penawaran)
CREATE TABLE IF NOT EXISTS project_offers (
  project_id          INT UNSIGNED PRIMARY KEY,
  status              ENUM('draft','dibuka','terpenuhi','ditutup') NOT NULL DEFAULT 'draft',
  scheme              ENUM('bagi_hasil','tetap') NOT NULL DEFAULT 'bagi_hasil',
  capital_needed      DECIMAL(18,2) NOT NULL DEFAULT 0,
  min_ticket          DECIMAL(18,2) NULL,
  investor_share_pct  DECIMAL(5,2) NULL,
  fixed_return_pct    DECIMAL(6,2) NULL,
  duration_months     TINYINT UNSIGNED NOT NULL DEFAULT 3,
  confidence          ENUM('kasar','estimasi','pasti') NOT NULL DEFAULT 'kasar',
  range_down_pct      TINYINT UNSIGNED NOT NULL DEFAULT 30,
  range_up_pct        TINYINT UNSIGNED NOT NULL DEFAULT 10,
  deadline            DATE NULL,
  pitch               TEXT NULL,
  risks               TEXT NULL,
  payout_note         VARCHAR(255) NULL,
  updated_by          INT UNSIGNED NULL,
  created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_offer_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_offer_user FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Minat investor terhadap penawaran
CREATE TABLE IF NOT EXISTS project_interests (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  project_id  INT UNSIGNED NOT NULL,
  user_id     INT UNSIGNED NOT NULL,
  amount      DECIMAL(18,2) NOT NULL,
  note        VARCHAR(500) NULL,
  status      ENUM('baru','dihubungi','komitmen','batal') NOT NULL DEFAULT 'baru',
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at  DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_interest (project_id, user_id),
  INDEX idx_interest_status (status),
  CONSTRAINT fk_int_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
  CONSTRAINT fk_int_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;

-- ===== Buku kas (v9) =====
-- Transaksi kas selain biaya: uang masuk (termin, modal, pinjaman) & keluar non-biaya (pajak, pengembalian dana).
-- Biaya proyek & operasional tetap di tabel expenses dan digabung di tampilan buku kas.
CREATE TABLE IF NOT EXISTS cash_tx (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  tx_date        DATE NOT NULL,
  direction      ENUM('in','out') NOT NULL,
  category       VARCHAR(60)  NOT NULL,
  party          VARCHAR(150) NULL,
  description    VARCHAR(255) NULL,
  amount         DECIMAL(18,2) NOT NULL,
  project_id     INT UNSIGNED NULL,
  fund           VARCHAR(20)  NULL,
  file_path      VARCHAR(255) NULL,
  original_name  VARCHAR(255) NULL,
  mime_type      VARCHAR(100) NULL,
  file_size      INT UNSIGNED NULL,
  created_by     INT UNSIGNED NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_cash_date (tx_date),
  INDEX idx_cash_project (project_id),
  CONSTRAINT fk_cash_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE SET NULL,
  CONSTRAINT fk_cash_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Saldo awal per tahun (tahun pertama wajib diisi; tahun berikutnya otomatis dari saldo akhir, bisa dikoreksi)
CREATE TABLE IF NOT EXISTS cash_opening (
  year        SMALLINT UNSIGNED PRIMARY KEY,
  amount      DECIMAL(18,2) NOT NULL DEFAULT 0,
  note        VARCHAR(255) NULL,
  updated_by  INT UNSIGNED NULL,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Tempat sampah: transaksi/biaya yang dihapus disimpan utuh agar bisa dipulihkan
CREATE TABLE IF NOT EXISTS cash_trash (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  kind        ENUM('tx','expense') NOT NULL,
  ref_id      INT UNSIGNED NOT NULL,
  data        MEDIUMTEXT NOT NULL,
  label       VARCHAR(255) NULL,
  amount      DECIMAL(18,2) NOT NULL DEFAULT 0,
  owner_id    INT UNSIGNED NULL,
  deleted_by  INT UNSIGNED NULL,
  deleted_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_trash_date (deleted_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pengaturan sederhana (nama sumber dana, kategori tambahan, dll.)
CREATE TABLE IF NOT EXISTS app_settings (
  k           VARCHAR(60) PRIMARY KEY,
  v           TEXT NULL,
  updated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== Sesi & perangkat (v10) =====
-- Setiap login = satu baris. Dipakai untuk membatasi jumlah perangkat bersamaan,
-- mengeluarkan perangkat dari jarak jauh, dan mendeteksi akun yang dipakai bersama.
CREATE TABLE IF NOT EXISTS user_sessions (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  user_id       INT UNSIGNED NOT NULL,
  token_hash    CHAR(64) NOT NULL,
  ip            VARCHAR(45) NULL,
  last_ip       VARCHAR(45) NULL,
  user_agent    VARCHAR(255) NULL,
  device        VARCHAR(80) NULL,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  ended_at      DATETIME NULL,
  end_reason    VARCHAR(20) NULL,
  UNIQUE KEY uq_sess_token (token_hash),
  INDEX idx_sess_user (user_id, ended_at),
  CONSTRAINT fk_sess_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== Invoice & faktur (v12) =====
-- Invoice keluar dibuat dari template portal (nomor otomatis 001/INV/CTU/XII/2026).
CREATE TABLE IF NOT EXISTS invoices_out (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  number         VARCHAR(60)  NOT NULL,
  seq            INT UNSIGNED NOT NULL,
  inv_year       SMALLINT UNSIGNED NOT NULL,
  inv_date       DATE NOT NULL,
  due_date       DATE NULL,
  project_id     INT UNSIGNED NULL,
  client_name    VARCHAR(150) NOT NULL,
  client_address VARCHAR(255) NULL,
  client_npwp    VARCHAR(30)  NULL,
  subject        VARCHAR(255) NULL,
  tax_mode       VARCHAR(10)  NOT NULL DEFAULT 'ppn',
  discount       DECIMAL(18,2) NOT NULL DEFAULT 0,
  subtotal       DECIMAL(18,2) NOT NULL DEFAULT 0,
  dpp            DECIMAL(18,2) NOT NULL DEFAULT 0,
  ppn            DECIMAL(18,2) NOT NULL DEFAULT 0,
  total          DECIMAL(18,2) NOT NULL DEFAULT 0,
  bank_key       VARCHAR(20)  NULL,
  signer_name    VARCHAR(150) NULL,
  signer_title   VARCHAR(100) NULL,
  notes          TEXT NULL,
  status         VARCHAR(10)  NOT NULL DEFAULT 'terbit',
  created_by     INT UNSIGNED NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_invout_number (number),
  INDEX idx_invout_year (inv_year, seq),
  INDEX idx_invout_project (project_id),
  CONSTRAINT fk_invout_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE SET NULL,
  CONSTRAINT fk_invout_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS invoice_out_items (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  invoice_id  INT UNSIGNED NOT NULL,
  sort        SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  description VARCHAR(255) NOT NULL,
  qty         DECIMAL(14,2) NOT NULL DEFAULT 1,
  unit        VARCHAR(30)  NULL,
  price       DECIMAL(18,2) NOT NULL DEFAULT 0,
  INDEX idx_invitem_inv (invoice_id, sort),
  CONSTRAINT fk_invitem_inv FOREIGN KEY (invoice_id) REFERENCES invoices_out(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pembayaran yang diterima atas invoice keluar (+ PPh yang dipotong klien)
CREATE TABLE IF NOT EXISTS invoice_out_payments (
  id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  invoice_id  INT UNSIGNED NOT NULL,
  pay_date    DATE NOT NULL,
  amount      DECIMAL(18,2) NOT NULL,
  pph         DECIMAL(18,2) NOT NULL DEFAULT 0,
  ppn_wapu    DECIMAL(18,2) NOT NULL DEFAULT 0,
  fee         DECIMAL(18,2) NOT NULL DEFAULT 0,
  cash_tx_id  INT UNSIGNED NULL,
  note        VARCHAR(255) NULL,
  created_by  INT UNSIGNED NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_invpay_inv (invoice_id),
  CONSTRAINT fk_invpay_inv FOREIGN KEY (invoice_id) REFERENCES invoices_out(id) ON DELETE CASCADE,
  CONSTRAINT fk_invpay_cash FOREIGN KEY (cash_tx_id) REFERENCES cash_tx(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Invoice masuk (tagihan vendor). Saat dibayar bisa langsung dicatat sebagai biaya (expense_id).
CREATE TABLE IF NOT EXISTS invoices_in (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  vendor         VARCHAR(150) NOT NULL,
  number         VARCHAR(80)  NULL,
  inv_date       DATE NOT NULL,
  due_date       DATE NULL,
  project_id     INT UNSIGNED NULL,
  description    VARCHAR(255) NULL,
  amount         DECIMAL(18,2) NOT NULL,
  ppn_amount     DECIMAL(18,2) NOT NULL DEFAULT 0,
  paid_date      DATE NULL,
  expense_id     INT UNSIGNED NULL,
  file_path      VARCHAR(255) NULL,
  original_name  VARCHAR(255) NULL,
  mime_type      VARCHAR(100) NULL,
  file_size      INT UNSIGNED NULL,
  created_by     INT UNSIGNED NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_invin_date (inv_date),
  INDEX idx_invin_project (project_id),
  CONSTRAINT fk_invin_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE SET NULL,
  CONSTRAINT fk_invin_exp FOREIGN KEY (expense_id) REFERENCES expenses(id) ON DELETE SET NULL,
  CONSTRAINT fk_invin_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Faktur pajak masukan (direction=in) & keluaran (direction=out)
CREATE TABLE IF NOT EXISTS tax_invoices (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  direction      VARCHAR(3)   NOT NULL,
  number         VARCHAR(40)  NOT NULL,
  fdate          DATE NOT NULL,
  party_name     VARCHAR(200) NOT NULL,
  party_npwp     VARCHAR(30)  NULL,
  dpp            DECIMAL(18,2) NOT NULL DEFAULT 0,
  ppn            DECIMAL(18,2) NOT NULL DEFAULT 0,
  masa           CHAR(7)      NOT NULL,
  is_done        TINYINT(1)   NOT NULL DEFAULT 0,
  fstatus        VARCHAR(20)  NULL,
  doc_url        VARCHAR(255) NULL,
  invoice_out_id INT UNSIGNED NULL,
  invoice_in_id  INT UNSIGNED NULL,
  expense_id     INT UNSIGNED NULL,
  note           VARCHAR(255) NULL,
  file_path      VARCHAR(255) NULL,
  original_name  VARCHAR(255) NULL,
  mime_type      VARCHAR(100) NULL,
  file_size      INT UNSIGNED NULL,
  created_by     INT UNSIGNED NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_taxinv (direction, number),
  INDEX idx_taxinv_masa (direction, masa),
  CONSTRAINT fk_taxinv_out FOREIGN KEY (invoice_out_id) REFERENCES invoices_out(id) ON DELETE SET NULL,
  CONSTRAINT fk_taxinv_in FOREIGN KEY (invoice_in_id) REFERENCES invoices_in(id) ON DELETE SET NULL,
  CONSTRAINT fk_taxinv_exp FOREIGN KEY (expense_id) REFERENCES expenses(id) ON DELETE SET NULL,
  CONSTRAINT fk_taxinv_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ===== Kuitansi (v14) =====
-- Kuitansi penerimaan uang: dari pembayaran invoice keluar atau dibuat manual. Nomor 001/KWT/CTU/XII/2026.
CREATE TABLE IF NOT EXISTS receipts (
  id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  number         VARCHAR(60)  NOT NULL,
  seq            INT UNSIGNED NOT NULL,
  rc_year        SMALLINT UNSIGNED NOT NULL,
  rc_date        DATE NOT NULL,
  received_from  VARCHAR(150) NOT NULL,
  amount         DECIMAL(18,2) NOT NULL,
  purpose        VARCHAR(255) NOT NULL,
  pay_method     VARCHAR(255) NULL,
  invoice_out_id INT UNSIGNED NULL,
  payment_id     INT UNSIGNED NULL,
  project_id     INT UNSIGNED NULL,
  signer_name    VARCHAR(150) NULL,
  signer_title   VARCHAR(100) NULL,
  status         VARCHAR(10)  NOT NULL DEFAULT 'terbit',
  created_by     INT UNSIGNED NULL,
  created_at     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     DATETIME NULL ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_receipt_number (number),
  INDEX idx_receipt_year (rc_year, seq),
  INDEX idx_receipt_pay (payment_id),
  CONSTRAINT fk_receipt_inv FOREIGN KEY (invoice_out_id) REFERENCES invoices_out(id) ON DELETE SET NULL,
  CONSTRAINT fk_receipt_pay FOREIGN KEY (payment_id) REFERENCES invoice_out_payments(id) ON DELETE SET NULL,
  CONSTRAINT fk_receipt_project FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE SET NULL,
  CONSTRAINT fk_receipt_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
