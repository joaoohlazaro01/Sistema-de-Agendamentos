CREATE DATABASE IF NOT EXISTS nail_agendamentos
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;

USE nail_agendamentos;

CREATE TABLE IF NOT EXISTS usuarios (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  nome VARCHAR(120) NOT NULL,
  email VARCHAR(190) NOT NULL UNIQUE,
  telefone VARCHAR(30) NOT NULL,
  senha VARCHAR(255) NOT NULL,
  perfil ENUM('cliente', 'admin') NOT NULL DEFAULT 'cliente',
  criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS servicos (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  nome VARCHAR(160) NOT NULL UNIQUE,
  preco_centavos INT UNSIGNED NOT NULL,
  duracao_minutos SMALLINT UNSIGNED NOT NULL,
  ativo TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS dias_agenda (
  dia DATE NOT NULL PRIMARY KEY
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS horarios_funcionamento (
  dia_semana TINYINT UNSIGNED NOT NULL PRIMARY KEY,
  aberto TINYINT(1) NOT NULL DEFAULT 0,
  hora_inicio TIME NOT NULL DEFAULT '09:00:00',
  hora_fim TIME NOT NULL DEFAULT '18:00:00'
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS recuperacoes_senha (
  usuario_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  codigo_hash VARCHAR(255) NOT NULL,
  expira_em DATETIME NOT NULL,
  tentativas TINYINT UNSIGNED NOT NULL DEFAULT 0,
  enviado_em DATETIME NOT NULL,
  inicio_janela DATETIME NOT NULL,
  envios_na_janela TINYINT UNSIGNED NOT NULL DEFAULT 0,
  CONSTRAINT fk_recuperacao_usuario FOREIGN KEY (usuario_id) REFERENCES usuarios(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS agendamentos (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  cliente_id BIGINT UNSIGNED NOT NULL,
  servico_id BIGINT UNSIGNED NOT NULL,
  data_hora DATETIME NOT NULL,
  duracao_minutos SMALLINT UNSIGNED NOT NULL,
  observacoes VARCHAR(500) NOT NULL DEFAULT '',
  status ENUM('confirmado', 'concluido', 'cancelado') NOT NULL DEFAULT 'confirmado',
  criado_em TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_agendamento_dia_status (data_hora, status),
  INDEX idx_agendamento_cliente (cliente_id, data_hora),
  CONSTRAINT fk_agendamento_cliente FOREIGN KEY (cliente_id) REFERENCES usuarios(id),
  CONSTRAINT fk_agendamento_servico FOREIGN KEY (servico_id) REFERENCES servicos(id)
) ENGINE=InnoDB;

INSERT INTO servicos (nome, preco_centavos, duracao_minutos) VALUES
  ('Alongamento molde F1', 12000, 120),
  ('Manutenção molde F1', 8000, 90),
  ('Postiça realista', 6000, 90),
  ('Banho de gel', 7000, 60),
  ('Blindagem + esmaltação em gel', 9000, 90),
  ('Pedicure tradicional', 4000, 40),
  ('Manicure tradicional', 3500, 40),
  ('Mãos + pés tradicional', 7000, 90),
  ('Pedicure com esmaltação em gel', 4000, 40),
  ('Conserto de unha (por unha)', 800, 30)
ON DUPLICATE KEY UPDATE
  preco_centavos = VALUES(preco_centavos),
  duracao_minutos = VALUES(duracao_minutos);

INSERT INTO horarios_funcionamento (dia_semana, aberto, hora_inicio, hora_fim) VALUES
  (1, 1, '09:00:00', '18:00:00'),
  (2, 1, '09:00:00', '18:00:00'),
  (3, 1, '09:00:00', '18:00:00'),
  (4, 1, '09:00:00', '18:00:00'),
  (5, 1, '09:00:00', '18:00:00'),
  (6, 1, '09:00:00', '18:00:00'),
  (7, 0, '09:00:00', '18:00:00')
ON DUPLICATE KEY UPDATE
  dia_semana = VALUES(dia_semana);
