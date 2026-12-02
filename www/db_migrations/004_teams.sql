-- Teams: an admin groups people into teams, and the team leaderboard adds up
-- each team's points (lib/TeamManagement.php). Two new tables; nothing that
-- already exists changes, so the site keeps working before this is applied
-- (only the team pages need it).

-- ===== Teams =====
-- Teams an admin makes up (Admin -> Teams) and puts people in. A person is in
-- at most one team. The team leaderboard adds up its members' points
-- (lib/TeamManagement.php); nothing about points is stored here.
CREATE TABLE IF NOT EXISTS teams (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(60) NOT NULL UNIQUE,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS team_members (
  user_id INT NOT NULL PRIMARY KEY COMMENT 'One team per person',
  team_id INT NOT NULL,
  joined_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_tm_team (team_id),
  CONSTRAINT fk_tm_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  CONSTRAINT fk_tm_team FOREIGN KEY (team_id) REFERENCES teams(id) ON DELETE CASCADE
) ENGINE=InnoDB;
