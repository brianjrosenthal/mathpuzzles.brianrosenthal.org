-- Answers, trophies and avatars: readers can type an answer to a puzzle and
-- have it checked (puzzles.answer, puzzle_answers), users win trophies
-- (user_trophies) and pick a picture for themselves (users.avatar).

ALTER TABLE users ADD COLUMN avatar VARCHAR(30) NOT NULL DEFAULT '' COMMENT 'Key of the picture the user chose (lib/Avatars.php); empty = not chosen yet' AFTER email_verified_at;

ALTER TABLE puzzles ADD COLUMN answer VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'What a reader''s answer is checked against (lib/AnswerChecker.php); empty = the puzzle cannot be answered on the site' AFTER further_markdown;

-- ===== Puzzle answers =====
-- Every answer a signed-in reader types into a puzzle's "Your answer" box,
-- right or wrong, with the explanation they may add. A puzzle counts as
-- solved by a user once one row for the pair has is_correct = 1.
CREATE TABLE IF NOT EXISTS puzzle_answers (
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
CREATE TABLE IF NOT EXISTS user_trophies (
  user_id INT NOT NULL,
  trophy_key VARCHAR(40) NOT NULL,
  awarded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, trophy_key),
  CONSTRAINT fk_ut_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;
