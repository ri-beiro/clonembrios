<?php
class Database {
    private $host;
    private $db_name;
    private $username;
    private $password;
    private $ssl_ca;
    public $conn;

    public function __construct() {
        // SECURITY: Sem fallback hardcoded. Todas as credenciais devem vir do ambiente (.env / variáveis do servidor).
        $this->host     = getenv('MYSQL_HOST');
        # $this->db_name  = getenv('MYSQL_DATABASE') ?: 'mbescala';
        $this->db_name  = getenv('MYSQL_DATABASE');
        $this->username = getenv('MYSQL_USERNAME');
        $dbPass         = getenv('MYSQL_PASSWORD');
        $sslCa          = getenv('MYSQL_SSL_CA');
        if ($dbPass === false || $dbPass === '') {
            throw new \RuntimeException('FATAL: Variável de ambiente MYSQL_PASSWORD não definida. Configure o arquivo .env ou as variáveis do servidor.');
        }
        if ($sslCa === false || $sslCa === '' || !is_readable($sslCa)) {
            throw new \RuntimeException('FATAL: MYSQL_SSL_CA deve indicar um certificado CA legível para a conexão MySQL.');
        }
        $this->password = $dbPass;
        $this->ssl_ca   = $sslCa;
    }

    public function getConnection() {
        $this->conn = null;
        try {
            $this->conn = new PDO("mysql:host=" . $this->host . ";dbname=" . $this->db_name . ";charset=utf8mb4", $this->username, $this->password, [
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET wait_timeout=28800, interactive_timeout=28800, net_read_timeout=120, net_write_timeout=120",
                PDO::MYSQL_ATTR_SSL_CA => $this->ssl_ca,
                PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true,
            ]);
            $this->conn->exec("set names utf8mb4");
            $this->conn->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            // O startup somente conecta; alterações estruturais pertencem à migration explícita.
        } catch(PDOException $exception){
            // Silently fallback or return exception for frontend mapping
            throw new Exception("Erro de conexão ao banco: " . $exception->getMessage());
        }
        return $this->conn;
    }

}
?>
