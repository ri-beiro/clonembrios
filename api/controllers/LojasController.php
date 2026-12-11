<?php
/** Cadastro manual e importação de lojas no cache existente, sem TomTom e sem schema novo. */
require_once __DIR__ . '/../services/LojaCadastroService.php';
class LojasController {
    private LojaCadastroService $service;
    private string $perfil;
    private PDO $db;
    private string $cd;

    public function __construct(string $sigla_cd, string $perfil) {
        $this->db=(new Database())->getConnection();$this->cd=$sigla_cd;
        $this->service = new LojaCadastroService($this->db, $sigla_cd);
        $this->perfil = $perfil;
    }

    public function processRequest(string $action): void {
        try {
            if(in_array($action,['referencias_v9820','salvar_referencia_v9820'],true)){
                if($this->perfil!=='admin'||$this->cd!=='CDFT'){http_response_code(403);echo json_encode(['status'=>'erro','msg'=>'Base direcional exclusiva da administração CDFT.']);return;}
                require_once __DIR__.'/../services/ReferenciasDeslocamentoV9820.php';
                $svc=new ReferenciasDeslocamentoV9820($this->db,$this->cd);
                try{
                    if($action==='referencias_v9820'&&$_SERVER['REQUEST_METHOD']==='GET')$r=$svc->listar();
                    elseif($action==='salvar_referencia_v9820'&&$_SERVER['REQUEST_METHOD']==='POST'){$d=json_decode(file_get_contents('php://input'),true);if(!is_array($d))throw new InvalidArgumentException('Dados inválidos.');$r=$svc->salvar($d,(int)($_SESSION['user_id']??0));}
                    else{http_response_code(405);echo json_encode(['status'=>'erro','msg'=>'Método inválido.']);return;}
                    echo json_encode($r,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
                }catch(PDOException $e){if((int)($e->errorInfo[1]??0)===1146){http_response_code(409);echo json_encode(['status'=>'erro','msg'=>'Base direcional ainda não instalada. Solicite a migration V98.20 ao administrador.']);return;}throw $e;}
                catch(DomainException $e){http_response_code(409);echo json_encode(['status'=>'erro','msg'=>$e->getMessage()]);}
                return;
            }
            if ($_SERVER['REQUEST_METHOD'] === 'GET' && $action === 'listar') {
                echo json_encode($this->service->listar(), JSON_UNESCAPED_UNICODE);
                return;
            }
            if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !in_array($action, ['previa', 'aplicar'], true)) {
                http_response_code(404);
                echo json_encode(['status'=>'erro','msg'=>'Ação inexistente.']);
                return;
            }
            if ($this->perfil !== 'admin') {
                http_response_code(403);
                echo json_encode(['status'=>'erro','msg'=>'Apenas administradores podem alterar o cadastro de lojas.']);
                return;
            }
            $data = json_decode(file_get_contents('php://input'), true);
            if (!is_array($data) || !isset($data['linhas']) || !is_array($data['linhas'])) {
                http_response_code(422);
                echo json_encode(['status'=>'erro','msg'=>'Informe as linhas do cadastro.']);
                return;
            }
            $overwrite = ($data['sobrescrever'] ?? false) === true;
            if ($action === 'previa') {
                echo json_encode($this->service->previa($data['linhas'], $overwrite), JSON_UNESCAPED_UNICODE);
            } else {
                echo json_encode($this->service->aplicar($data['linhas'], $overwrite,
                    (string)($data['token'] ?? ''), function_exists('getUsername') ? getUsername() : 'sistema'),
                    JSON_UNESCAPED_UNICODE);
            }
        } catch (InvalidArgumentException $e) {
            http_response_code(422);
            echo json_encode(['status'=>'erro','msg'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
        } catch (PDOException $e) {
            error_log('[MBEscala/Loja] erro de persistencia: ' . $e->getCode());
            http_response_code(500);
            echo json_encode(['status'=>'erro','msg'=>'Falha ao gravar cadastro de lojas. Nenhuma alteração parcial foi confirmada.']);
        } catch (RuntimeException $e) {
            http_response_code(409);
            echo json_encode(['status'=>'erro','msg'=>$e->getMessage()], JSON_UNESCAPED_UNICODE);
        } catch (Throwable $e) {
            error_log('[MBEscala/Loja] falha inesperada: ' . get_class($e));
            http_response_code(500);
            echo json_encode(['status'=>'erro','msg'=>'Falha interna no cadastro de lojas.']);
        }
    }
}
