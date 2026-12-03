-- Each person has a school grade, and "Write me a puzzle" writes for it
-- (UserManagement::GRADES, lib/puzzlegen/grade-*.md). Everyone starts in 4th
-- grade, which is what puzzles were written for until now. The site keeps
-- working before this is applied (everyone is simply treated as 4th grade);
-- only saving a grade in Admin needs it.

ALTER TABLE users ADD COLUMN grade TINYINT NOT NULL DEFAULT 4 COMMENT 'School grade puzzles are written for: 0 = kindergarten, 1-8 (UserManagement::GRADES)' AFTER avatar;
