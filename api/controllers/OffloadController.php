<?php
declare(strict_types=1);

require_once __DIR__ . '/../services/OffloadCadastroService.php';

/** Endpoints de offload, isolados do motor de rotas ate a TASK 004. */
final class OffloadController
{
    private OffloadCadastroService $service;
    private string $perfil;

    public function __construct(string $cd, string $perfil)
    {
        $this->service = new OffloadCadastroService((new Database())->getConnection(), $cd,
            function_exists('getUsername') ? getUsername() : '');
        $this->perfil = $perfil;
    }

    public function processRequest(string $action): void
    {
        try {
            $metodo = $_SERVER['REQUEST_METHOD'] ?? 'GET';
            if ($metodo === 'GET' && $action === 'listar') {
                echo json_encode($this->service->listar(), JSON_UNESCAPED_UNICODE);
                return;
            }
            if ($metodo !== 'POST' || !in_array($action, ['salvar_loja', 'salvar_regra', 'previa_cxs', 'aplicar_cxs', 'previa_tipos', 'aplicar_tipos'], true)) {
                http_response_code(404);
                echo json_encode(['status'=>'erro', 'msg'=>'Acao inexistente.']);
                return;
            }
            if ($this->perfil !== 'admin') {
                http_response_code(403);
                echo json_encode(['status'=>'erro', 'msg'=>'Apenas administradores podem editar offload.']);
                return;
            }
            if ($action === 'salvar_regra' && (!function_exists('isSuperAdmin') || !isSuperAdmin())) {
                http_response_code(403);
                echo json_encode(['status'=>'erro', 'msg'=>'Somente superadministradores podem alterar regras globais de offload.']);
                return;
            }
            $data = json_decode(file_get_contents('php://input'), true);
            if (!is_array($data)) {
                throw new InvalidArgumentException('Envie um objeto JSON valido.');
            }
            if ($action === 'previa_tipos' || $action === 'aplicar_tipos') {
                require_once __DIR__ . '/../services/OffloadTiposImportacaoService.php';
                $tipos = new OffloadTiposImportacaoService((new Database())->getConnection(),
                    function_exists('getSigla') ? getSigla() : '',
                    function_exists('getUsername') ? getUsername() : '',
                    (string)($_SESSION['csrf_token'] ?? ''));
                if (!isset($data['linhas']) || !is_array($data['linhas'])) {
                    throw new InvalidArgumentException('Informe as lojas classificadas no Excel.');
                }
                $result = $action === 'previa_tipos'
                    ? $tipos->previa($data['linhas'])
                    : $tipos->aplicar($data['linhas'], (string)($data['token'] ?? ''));
            } elseif ($action === 'previa_cxs' || $action === 'aplicar_cxs') {
                require_once __DIR__ . '/../services/OffloadCxsImportacaoService.php';
                $cxs = new OffloadCxsImportacaoService((new Database())->getConnection(),
                    function_exists('getSigla') ? getSigla() : '',
                    function_exists('getUsername') ? getUsername() : '',
                    (string)($_SESSION['csrf_token'] ?? ''));
                if (!isset($data['linhas']) || !is_array($data['linhas'])) {
                    throw new InvalidArgumentException('Informe a lista de lojas com CXS.');
                }
                $result = $action === 'previa_cxs'
                    ? $cxs->previa($data['linhas'])
                    : $cxs->aplicar($data['linhas'], (string)($data['token'] ?? ''));
            } else {
                $result = $action === 'salvar_loja'
                    ? $this->service->salvarLoja($data)
                    : $this->service->salvarRegra($data);
            }
            echo json_encode($result, JSON_UNESCAPED_UNICODE);
        } catch (InvalidArgumentException $e) {
            http_response_code(422);
            echo json_encode(['status'=>'erro', 'msg'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
        } catch (PDOException $e) {
            error_log('[MBEscala/Offload] erro de banco: ' . $e->getCode());
            http_response_code(500);
            echo json_encode(['status'=>'erro','msg'=>'Erro ao acessar o cadastro de offload.']);
        } catch (RuntimeException $e) {
            http_response_code(409);
            echo json_encode(['status'=>'erro', 'msg'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) {
            error_log('[MBEscala/Offload] erro inesperado: ' . get_class($e));
            http_response_code(500);
            echo json_encode(['status'=>'erro','msg'=>'Falha interna no cadastro de offload.']);
        }
    }
}
