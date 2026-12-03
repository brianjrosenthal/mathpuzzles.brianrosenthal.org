-- Math Puzzles (scarsdalemath.com) application schema
-- Create the database, then load this file. This file always represents the
-- complete current schema; migrations in db_migrations/ exist only to upgrade
-- older production installations.
SET NAMES utf8mb4;
SET time_zone = '+00:00';

-- ===== Users =====
-- Email is the login identifier. An empty password_hash means the user cannot
-- sign in yet (admin-created accounts gain a password via the emailed
-- activation link). A NULL email marks an account that exists only to own a
-- site until an admin gives it an address (see deploy/seed-eve.sql).
CREATE TABLE users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  first_name VARCHAR(100) NOT NULL,
  last_name VARCHAR(100) NOT NULL,
  email VARCHAR(255) DEFAULT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL DEFAULT '',
  is_admin TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'App administrator',
  email_verify_token VARCHAR(64) DEFAULT NULL,
  email_verified_at DATETIME DEFAULT NULL,
  avatar VARCHAR(30) NOT NULL DEFAULT '' COMMENT 'Key of the picture the user chose (lib/Avatars.php); empty = not chosen yet',
  grade TINYINT NOT NULL DEFAULT 4 COMMENT 'School grade puzzles are written for: 0 = kindergarten, 1-8 (UserManagement::GRADES)',
  password_reset_token_hash CHAR(64) DEFAULT NULL,
  password_reset_expires_at DATETIME DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE INDEX idx_users_email_verify_token ON users(email_verify_token);
CREATE INDEX idx_users_pwreset_expires ON users(password_reset_expires_at);

-- ===== Settings key-value table =====
CREATE TABLE settings (
  id INT AUTO_INCREMENT PRIMARY KEY,
  key_name VARCHAR(191) NOT NULL UNIQUE,
  value LONGTEXT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

INSERT INTO settings (key_name, value) VALUES
  ('site_title', 'Math Puzzles'),
  ('timezone', 'America/New_York'),
  ('site_base_url', 'https://scarsdalemath.com')
ON DUPLICATE KEY UPDATE value=VALUES(value);

-- ===== Activity Log =====
-- Every write action and login is recorded here (see docs/php-guidelines.md).
CREATE TABLE activity_log (
  id INT AUTO_INCREMENT PRIMARY KEY,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  user_id INT NULL,
  action_type VARCHAR(64) NOT NULL,
  json_metadata LONGTEXT NULL,
  CONSTRAINT fk_activity_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE INDEX idx_al_created_at ON activity_log(created_at);
CREATE INDEX idx_al_user_id ON activity_log(user_id);
CREATE INDEX idx_al_action_type ON activity_log(action_type);

-- ===== Email Log =====
CREATE TABLE emails_sent (
  id INT AUTO_INCREMENT PRIMARY KEY,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  sent_by_user_id INT NULL,
  to_email VARCHAR(255) NOT NULL,
  to_name VARCHAR(255) DEFAULT NULL,
  cc_email VARCHAR(255) DEFAULT NULL,
  subject VARCHAR(500) NOT NULL,
  body_html LONGTEXT NOT NULL,
  success TINYINT(1) NOT NULL DEFAULT 0,
  error_message TEXT DEFAULT NULL,
  CONSTRAINT fk_emails_sent_user FOREIGN KEY (sent_by_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE INDEX idx_emails_sent_created_at ON emails_sent(created_at);
CREATE INDEX idx_emails_sent_user_id ON emails_sent(sent_by_user_id);
CREATE INDEX idx_emails_sent_to_email ON emails_sent(to_email);
CREATE INDEX idx_emails_sent_success ON emails_sent(success);

-- ===== Schema migrations =====
-- Which db_migrations/*.sql files have been applied (by Admin -> Migrations or
-- db_migrations/migrate.sh). A fresh install loads this file instead, so the
-- migrations that this file already contains are recorded as applied below.
CREATE TABLE schema_migrations (
  filename VARCHAR(255) NOT NULL PRIMARY KEY,
  applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

INSERT IGNORE INTO schema_migrations (filename) VALUES
  ('001_initial_schema.sql'),
  ('002_puzzle_generations.sql'),
  ('003_answers_trophies_avatars.sql'),
  ('004_teams.sql'),
  ('005_user_grade.sql');

-- ===== Sites =====
-- One public puzzle site per user: its branding and About page, the slug that
-- serves it at /{slug}/ on the main host and at {slug}.<main host>, and the
-- optional custom domain (e.g. puzzles.example.org) that serves it at /. Admins set slug and domain;
-- the owner edits everything else.
CREATE TABLE sites (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL UNIQUE,
  slug VARCHAR(50) NOT NULL UNIQUE,
  domain VARCHAR(255) DEFAULT NULL UNIQUE COMMENT 'Lowercase hostname, no scheme or port; NULL = no custom domain',
  title VARCHAR(150) NOT NULL,
  tagline VARCHAR(255) NOT NULL DEFAULT '',
  about_markdown LONGTEXT NOT NULL,
  accent_color VARCHAR(20) NOT NULL DEFAULT 'rust' COMMENT 'Palette key, see SiteManagement::ACCENTS',
  is_public TINYINT(1) NOT NULL DEFAULT 1 COMMENT '0 = only the owner/admin can view the site',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_sites_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ===== Puzzles =====
-- The posts of a child's site. A puzzle is the question plus an optional
-- hint, solution and "go further" follow-up, each in Markdown. Only published
-- puzzles appear on the public site, newest published_at first. Slugs are
-- unique per user and form the URL /puzzles/{slug}/. topics is a
-- comma-separated list of up to three lowercase labels ("strategy,patterns").
-- ON DELETE RESTRICT on users: a user with puzzles cannot be deleted until
-- the puzzles are removed.
CREATE TABLE puzzles (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  slug VARCHAR(80) NOT NULL,
  title VARCHAR(150) NOT NULL,
  teaser VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'One or two sentences for lists; empty = start of the question',
  topics VARCHAR(255) NOT NULL DEFAULT '',
  difficulty TINYINT NOT NULL DEFAULT 1 COMMENT '1-3 stars',
  question_markdown LONGTEXT NOT NULL,
  hint_markdown LONGTEXT NOT NULL,
  solution_markdown LONGTEXT NOT NULL,
  further_markdown LONGTEXT NOT NULL,
  answer VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'What a reader''s answer is checked against (lib/AnswerChecker.php); empty = the puzzle cannot be answered on the site',
  is_published TINYINT(1) NOT NULL DEFAULT 0,
  published_at DATETIME DEFAULT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_puzzles_user_slug (user_id, slug),
  CONSTRAINT fk_puzzles_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE INDEX idx_puzzles_user_published ON puzzles(user_id, is_published, published_at);

-- Seed admin so a fresh install can be signed into immediately: email
-- "brian.rosenthal@gmail.com", password "mathpuzzles". Change the password
-- after first login. Regenerate the hash with:
--   php -r "echo password_hash('mathpuzzles', PASSWORD_DEFAULT);"
INSERT INTO users (first_name, last_name, email, password_hash, is_admin, email_verified_at)
VALUES ('Brian', 'Rosenthal', 'brian.rosenthal@gmail.com', '$2y$12$udBfKKOhnYSVswGMJ18TAOXVWUx9D/ZctV/yROre5rT3J9p0Z6bAG', 1, NOW());

-- ===== Puzzle generations =====
-- One row per press of "Write me a puzzle": a background job that asks Claude
-- for a puzzle (lib/puzzlegen/generate_puzzle.py) and publishes it on
-- user_id's site. status: running -> importing -> done | failed.
-- message is shown to the child when the job failed: why.
CREATE TABLE puzzle_generations (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL COMMENT 'Whose site the puzzle is for',
  requested_by_user_id INT DEFAULT NULL COMMENT 'Who pressed the button (the owner or an admin)',
  requested_focus VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'What the puzzle should be about; empty = writer''s choice',
  status VARCHAR(20) NOT NULL DEFAULT 'running',
  puzzle_id INT DEFAULT NULL COMMENT 'The draft that was created',
  message TEXT DEFAULT NULL,
  model VARCHAR(100) NOT NULL DEFAULT '' COMMENT 'PUZZLEGEN_MODEL at the time; empty = the CLI default',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  finished_at DATETIME DEFAULT NULL,
  KEY idx_pg_user_created (user_id, created_at),
  CONSTRAINT fk_pg_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_pg_requested_by FOREIGN KEY (requested_by_user_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_pg_puzzle FOREIGN KEY (puzzle_id) REFERENCES puzzles(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- ===== Puzzle answers =====
-- Every answer a signed-in reader types into a puzzle's "Your answer" box,
-- right or wrong, with the explanation they may add. A puzzle counts as
-- solved by a user once one row for the pair has is_correct = 1.
CREATE TABLE puzzle_answers (
  id INT AUTO_INCREMENT PRIMARY KEY,
  puzzle_id INT NOT NULL,
  user_id INT NOT NULL,
  answer_text VARCHAR(255) NOT NULL,
  explanation TEXT DEFAULT NULL COMMENT 'Optional: how the reader worked it out, in their own words',
  is_correct TINYINT(1) NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_pa_user_correct (user_id, is_correct, puzzle_id),
  KEY idx_pa_puzzle (puzzle_id, is_correct),
  CONSTRAINT fk_pa_puzzle FOREIGN KEY (puzzle_id) REFERENCES puzzles(id) ON DELETE CASCADE,
  CONSTRAINT fk_pa_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ===== Trophies =====
-- A trophy a user has won (keys in lib/TrophyManagement.php). Won once and
-- kept: unpublishing a puzzle later does not take a trophy away.
CREATE TABLE user_trophies (
  user_id INT NOT NULL,
  trophy_key VARCHAR(40) NOT NULL,
  awarded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, trophy_key),
  CONSTRAINT fk_ut_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ===== Teams =====
-- Teams an admin makes up (Admin -> Teams) and puts people in. A person is in
-- at most one team. The team leaderboard adds up its members' points
-- (lib/TeamManagement.php); nothing about points is stored here.
CREATE TABLE teams (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(60) NOT NULL UNIQUE,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE team_members (
  user_id INT NOT NULL PRIMARY KEY COMMENT 'One team per person',
  team_id INT NOT NULL,
  joined_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_tm_team (team_id),
  CONSTRAINT fk_tm_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_tm_team FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE CASCADE
) ENGINE=InnoDB;
