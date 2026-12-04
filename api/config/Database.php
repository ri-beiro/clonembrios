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
        $sslCa = self::resolverCertificadoCa($sslCa);
        if ($sslCa !== '' && !is_readable($sslCa)) {
            throw new \RuntimeException('FATAL: MYSQL_SSL_CA deve indicar um certificado CA legível para a conexão MySQL.');
        }
        $this->password = $dbPass;
        $this->ssl_ca   = $sslCa;
    }

    /**
     * Aceita em MYSQL_SSL_CA:
     *  - caminho de um arquivo .pem;
     *  - "system": usa o pacote de CAs do sistema (provedores com certificado público);
     *  - "off": sem SSL (somente banco local de teste).
     * Ou o conteúdo do certificado em MYSQL_SSL_CA_PEM (gravado em /tmp), útil na Vercel.
     */
    private static function resolverCertificadoCa($sslCa): string {
        $pem = getenv('MYSQL_SSL_CA_PEM');
        if (is_string($pem) && trim($pem) !== '') {
            $arquivo = sys_get_temp_dir() . '/mbescala-mysql-ca.pem';
            if (!is_file($arquivo) || file_get_contents($arquivo) !== $pem) {
                file_put_contents($arquivo, $pem);
            }
            return $arquivo;
        }
        $valor = is_string($sslCa) ? trim($sslCa) : '';
        if (strtolower($valor) === 'off') {
            return '';
        }
        if ($valor === '' || strtolower($valor) === 'system') {
            foreach (['/etc/pki/tls/certs/ca-bundle.crt', '/etc/ssl/certs/ca-certificates.crt', '/etc/ssl/cert.pem'] as $bundle) {
                if (is_readable($bundle)) return $bundle;
            }
            throw new \RuntimeException('FATAL: MYSQL_SSL_CA não definido e nenhum pacote de CAs do sistema foi encontrado.');
        }
        return $valor;
    }

    public function getConnection() {
        $this->conn = null;
        try {
            $port = getenv('MYSQL_PORT');
            $dsn = "mysql:host=" . $this->host . ($port ? ";port=" . (int) $port : "") . ";dbname=" . $this->db_name . ";charset=utf8mb4";
            $options = [
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET wait_timeout=28800, interactive_timeout=28800, net_read_timeout=120, net_write_timeout=120",
            ];
            if ($this->ssl_ca !== '') {
                $options[PDO::MYSQL_ATTR_SSL_CA] = $this->ssl_ca;
                $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
            }
            $this->conn = new PDO($dsn, $this->username, $this->password, $options);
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
