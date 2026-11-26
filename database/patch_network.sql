USE ccis_connect;

ALTER TABLE users
ADD COLUMN headline VARCHAR(160) NULL,
ADD COLUMN bio TEXT NULL,
ADD COLUMN specialization VARCHAR(160) NULL,
ADD COLUMN skills VARCHAR(500) NULL,
ADD COLUMN research_interests VARCHAR(500) NULL,
ADD COLUMN cover_photo VARCHAR(255) NULL;

ALTER TABLE posts
MODIFY post_type ENUM(
    'normal',
    'announcement',
    'event',
    'research',
    'achievement',
    'article',
    'discussion'
) DEFAULT 'normal';

CREATE TABLE IF NOT EXISTS connections (
    id INT AUTO_INCREMENT PRIMARY KEY,
    requester_id INT NOT NULL,
    addressee_id INT NOT NULL,
    status ENUM('pending', 'accepted', 'rejected', 'blocked') DEFAULT 'pending',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE (requester_id, addressee_id),
    INDEX (addressee_id, status),
    FOREIGN KEY (requester_id) REFERENCES users (id) ON DELETE CASCADE,
    FOREIGN KEY (addressee_id) REFERENCES users (id) ON DELETE CASCADE
);

UPDATE users
SET
    headline = 'Associate Professor · Cybersecurity Researcher',
    specialization = 'Cybersecurity',
    skills = 'Cybersecurity, Networking, Digital Forensics',
    research_interests = 'Information Assurance, Network Security',
    bio = 'Researcher and educator focused on cybersecurity awareness in higher education.'
WHERE
    username = 'maria.santos';

UPDATE users
SET
    headline = 'Assistant Professor · AI and Data Science',
    specialization = 'Artificial Intelligence',
    skills = 'Artificial Intelligence, Data Science, Software Development',
    research_interests = 'Machine Learning, Educational Data Mining',
    bio = 'Interested in collaborating on AI and data-driven research projects.'
WHERE
    username = 'juan.delacruz';

UPDATE users
SET
    headline = 'Faculty · Information Systems',
    specialization = 'Database Systems',
    skills = 'Database Systems, Cloud Computing, Web Development'
WHERE
    username IN ('jose.reyes', 'ana.garcia');
