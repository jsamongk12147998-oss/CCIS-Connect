CREATE DATABASE IF NOT EXISTS ccis_connect CHARACTER SET utf8mb4;

USE ccis_connect;

CREATE TABLE users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    faculty_id VARCHAR(30) UNIQUE,
    first_name VARCHAR(60),
    last_name VARCHAR(60),
    email VARCHAR(120) UNIQUE,
    username VARCHAR(60) UNIQUE,
    password VARCHAR(255),
    role ENUM('admin', 'faculty') DEFAULT 'faculty',
    department VARCHAR(80),
    position VARCHAR(80),
    contact_number VARCHAR(30),
    profile_photo VARCHAR(255),
    status ENUM('active', 'inactive') DEFAULT 'active',
    must_change_password TINYINT DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

CREATE TABLE announcements (
    id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(150),
    content TEXT,
    priority ENUM('normal', 'important', 'urgent') DEFAULT 'normal',
    created_by INT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (created_by) REFERENCES users (id)
);

CREATE TABLE water_bills (
    id INT AUTO_INCREMENT PRIMARY KEY,
    billing_period VARCHAR(40),
    total_bill DECIMAL(10, 2),
    due_date DATE,
    description TEXT,
    status VARCHAR(20) DEFAULT 'active',
    created_by INT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (created_by) REFERENCES users (id)
);

CREATE TABLE faculty_bills (
    id INT AUTO_INCREMENT PRIMARY KEY,
    water_bill_id INT,
    faculty_id INT,
    amount_due DECIMAL(10, 2),
    amount_paid DECIMAL(10, 2) DEFAULT 0,
    balance DECIMAL(10, 2),
    status ENUM('unpaid', 'partially_paid', 'paid', 'overdue') DEFAULT 'unpaid',
    due_date DATE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE (water_bill_id, faculty_id),
    INDEX (status),
    FOREIGN KEY (water_bill_id) REFERENCES water_bills (id) ON DELETE CASCADE,
    FOREIGN KEY (faculty_id) REFERENCES users (id),
    CHECK (balance >= 0)
);

CREATE TABLE payments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    faculty_bill_id INT,
    faculty_id INT,
    amount DECIMAL(10, 2),
    payment_method VARCHAR(40),
    paymongo_payment_id VARCHAR(80),
    paymongo_checkout_id VARCHAR(80),
    reference_number VARCHAR(60) UNIQUE,
    status ENUM(
        'pending',
        'paid',
        'failed',
        'cancelled',
        'refunded'
    ) DEFAULT 'pending',
    paid_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX (paymongo_checkout_id),
    FOREIGN KEY (faculty_bill_id) REFERENCES faculty_bills (id),
    FOREIGN KEY (faculty_id) REFERENCES users (id)
);

CREATE TABLE notifications (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT,
    title VARCHAR(120),
    message TEXT,
    type VARCHAR(30),
    is_read TINYINT DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX (user_id, is_read),
    FOREIGN KEY (user_id) REFERENCES users (id)
);

CREATE TABLE activity_logs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NULL,
    action VARCHAR(80),
    description TEXT,
    ip_address VARCHAR(45),
    user_agent VARCHAR(255),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE remember_tokens (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT,
    selector VARCHAR(32) UNIQUE,
    token_hash CHAR(64),
    expires_at DATETIME,
    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
);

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
