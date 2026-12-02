SET NAMES utf8mb4;
CREATE TABLE services(id INT AUTO_INCREMENT PRIMARY KEY, code CHAR(1) UNIQUE NOT NULL, name VARCHAR(100) NOT NULL, minutes INT NOT NULL DEFAULT 10, enabled BOOLEAN NOT NULL DEFAULT TRUE) ENGINE=InnoDB;
CREATE TABLE counters(id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) UNIQUE NOT NULL, enabled BOOLEAN NOT NULL DEFAULT TRUE) ENGINE=InnoDB;
CREATE TABLE counter_services(counter_id INT NOT NULL, service_id INT NOT NULL, PRIMARY KEY(counter_id,service_id), FOREIGN KEY(counter_id) REFERENCES counters(id), FOREIGN KEY(service_id) REFERENCES services(id)) ENGINE=InnoDB;
CREATE TABLE users(id INT AUTO_INCREMENT PRIMARY KEY, username VARCHAR(64) UNIQUE NOT NULL, password_hash VARCHAR(255) NOT NULL, role ENUM('admin','staff','triage') NOT NULL, enabled BOOLEAN NOT NULL DEFAULT TRUE) ENGINE=InnoDB;
CREATE TABLE user_counters(user_id INT NOT NULL, counter_id INT NOT NULL, PRIMARY KEY(user_id,counter_id), FOREIGN KEY(user_id) REFERENCES users(id), FOREIGN KEY(counter_id) REFERENCES counters(id)) ENGINE=InnoDB;
CREATE TABLE queue_mutex(id INT PRIMARY KEY) ENGINE=InnoDB;
INSERT INTO queue_mutex VALUES (1);
CREATE TABLE sequences(day DATE NOT NULL, service_id INT NOT NULL, n INT NOT NULL, PRIMARY KEY(day,service_id), FOREIGN KEY(service_id) REFERENCES services(id)) ENGINE=InnoDB;
CREATE TABLE tickets(
 id BIGINT AUTO_INCREMENT PRIMARY KEY, day DATE NOT NULL, service_id INT NOT NULL, number INT NOT NULL,
 state ENUM('waiting','called','serving','held','done','emergency','transferred','cancelled') NOT NULL DEFAULT 'waiting',
 priority TINYINT NOT NULL DEFAULT 0, counter_id INT NULL, predecessor BIGINT NULL UNIQUE,
 active_counter INT GENERATED ALWAYS AS (CASE WHEN state IN ('called','serving') THEN counter_id ELSE NULL END) STORED UNIQUE,
 token_hash BINARY(32) NOT NULL UNIQUE, expires_at DATETIME NOT NULL,
 registration ENUM('walkin','existing','new','card') NOT NULL, demo_ref VARCHAR(32),
 created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), queued_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
 started_at DATETIME(6), finished_at DATETIME(6),
 INDEX pick(day,state,service_id,priority,queued_at,id),
 UNIQUE(day,service_id,number), FOREIGN KEY(service_id) REFERENCES services(id),
 FOREIGN KEY(counter_id) REFERENCES counters(id), FOREIGN KEY(predecessor) REFERENCES tickets(id)
) ENGINE=InnoDB;
CREATE TABLE announcements(id BIGINT AUTO_INCREMENT PRIMARY KEY, ticket_id BIGINT NOT NULL, counter_id INT NOT NULL, created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), FOREIGN KEY(ticket_id) REFERENCES tickets(id), FOREIGN KEY(counter_id) REFERENCES counters(id)) ENGINE=InnoDB;
CREATE TABLE audit(id BIGINT AUTO_INCREMENT PRIMARY KEY, actor INT NULL, action VARCHAR(40) NOT NULL, ticket_id BIGINT NULL, detail JSON NOT NULL, created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6), FOREIGN KEY(actor) REFERENCES users(id), FOREIGN KEY(ticket_id) REFERENCES tickets(id)) ENGINE=InnoDB;
CREATE TABLE ratings(ticket_id BIGINT PRIMARY KEY, score TINYINT NOT NULL CHECK(score BETWEEN 1 AND 5), created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY(ticket_id) REFERENCES tickets(id)) ENGINE=InnoDB;
CREATE TABLE login_limits(key_hash BINARY(32) NOT NULL, time_bucket BIGINT NOT NULL, attempts INT NOT NULL, PRIMARY KEY(key_hash,time_bucket)) ENGINE=InnoDB;
