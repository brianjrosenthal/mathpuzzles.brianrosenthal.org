-- The "Write me a puzzle" button: background jobs that draft a puzzle with Claude
-- (lib/PuzzleGenerationManagement.php).

-- ===== Puzzle generations =====
-- One row per press of "Write me a puzzle": a background job that asks Claude
-- for a draft (lib/puzzlegen/generate_puzzle.py) and saves it as a draft
-- puzzle on user_id's site. status: running -> importing -> done | failed.
-- message is shown to the child: why it failed, or a note about the draft.
CREATE TABLE IF NOT EXISTS puzzle_generations (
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
