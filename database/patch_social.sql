USE ccis_connect;

CREATE TABLE IF NOT EXISTS posts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    content TEXT,
    image_path VARCHAR(255),
    post_type ENUM('normal', 'announcement', 'event') DEFAULT 'normal',
    visibility ENUM('ccis') DEFAULT 'ccis',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX (created_at),
    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS post_reactions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    post_id INT NOT NULL,
    user_id INT NOT NULL,
    reaction_type ENUM('like', 'love', 'celebrate', 'helpful') NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE (post_id, user_id),
    FOREIGN KEY (post_id) REFERENCES posts (id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS comments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    post_id INT NOT NULL,
    user_id INT NOT NULL,
    content TEXT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX (post_id),
    FOREIGN KEY (post_id) REFERENCES posts (id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
);

-- demo posts (only inserted if these demo users exist)
INSERT INTO
    posts (user_id, content, post_type)
SELECT
    id,
    'Reminder: CCIS faculty meeting on October 5, 2:00 PM at the Faculty Room. Please confirm your attendance.',
    'announcement'
FROM
    users
WHERE
    username = 'admin';

INSERT INTO
    posts (user_id, content)
SELECT
    id,
    'Good luck to everyone presenting their research proposals this week!'
FROM
    users
WHERE
    username = 'maria.santos';

INSERT INTO
    posts (user_id, content)
SELECT
    id,
    'Does anyone have the updated schedule for the faculty development seminar?'
FROM
    users
WHERE
    username = 'juan.delacruz';
