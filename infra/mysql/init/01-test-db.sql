-- Banco separado para a suíte de testes (RefreshDatabase nunca toca em `proposals`)
CREATE DATABASE IF NOT EXISTS proposals_test;
GRANT ALL PRIVILEGES ON proposals_test.* TO 'app'@'%';
FLUSH PRIVILEGES;
