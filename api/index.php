<?php
/**
 * api/index.php — MBEscala V2.6
 * Roteador central de API com autenticação Multi-CD.
 */
// V98.16: preservar contrato JSON mesmo quando uma revisão gera saída inesperada.
// Não alterar respostas de outros módulos ou preflight CORS.
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'OPTIONS' && preg_match('~/api/rotas/malha_v987_(?:ativar|registrar|listar|backup)/?$~D', (string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH))) {
    require_once __DIR__ . '/services/MalhaRespostaV9816.php';
    MalhaRespostaV9816::iniciar();
}
require_once __DIR__ . '/../bootstrap.php';
require_once __DIR__ . '/config/ConciliacaoPdf.php';

$appUrl = getenv('APP_URL') ?: 'https://mbescala.apps.mbsandbox.com.br/';     //'https://tools.eficienciatower.com.br';
$allowedOrigins = array_values(array_unique(array_filter([
    rtrim($appUrl, '/'),
    'https://mbescala.apps.mbsandbox.com.br',
    'https://tools.eficienciatower.com.br',
    'http://tools.eficienciatower.com.br',
    'https://gestaomega.com.br',
    'http://localhost',
    'http://127.0.0.1'
])));
$httpOrigin = isset($_SERVER['HTTP_ORIGIN']) ? rtrim($_SERVER['HTTP_ORIGIN'], '/') : '';
// Mesma origem (ex.: o próprio domínio *.vercel.app do ambiente de teste) é sempre permitida.
$hostAtual = $_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? '';
if ($httpOrigin !== '' && $hostAtual !== '' && strcasecmp((string) parse_url($httpOrigin, PHP_URL_HOST) . (parse_url($httpOrigin, PHP_URL_PORT) ? ':' . parse_url($httpOrigin, PHP_URL_PORT) : ''), $hostAtual) === 0) {
    $allowedOrigins[] = $httpOrigin;
}

// Never reflect an untrusted origin. Requests without Origin are normal for same-origin calls.
if ($httpOrigin !== '') {
    if (!in_array($httpOrigin, $allowedOrigins, true)) {
        http_response_code(403);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['status' => 'erro', 'msg' => 'Origem não autorizada.']);
        exit();
    }
    header('Access-Control-Allow-Origin: ' . $httpOrigin);
    header('Vary: Origin');
}
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Max-Age: 3600");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, X-CSRF-Token, X-MBEscala-CD, X-Webhook-Secret");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit();
}

// ── Autenticação ──────────────────────────────────────────────────────────────
require_once __DIR__ . '/../auth/session.php';
require_once __DIR__ . '/../auth/permissoes_api.php';

$uri        = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$uri        = explode('/', rtrim((string) $uri, '/'));
$base_index = array_search('api', $uri, true);

if ($base_index === false) {
    http_response_code(404);
    echo json_encode(["message" => "Invalid path"]);
    exit();
}

$endpoint = isset($uri[$base_index + 1]) ? $uri[$base_index + 1] : '';
$action   = isset($uri[$base_index + 2]) ? $uri[$base_index + 2] : '';
if (count($uri) > $base_index + 3) {
    http_response_code(404);
    echo json_encode(['status' => 'erro', 'msg' => 'Rota não encontrada.']);
    exit();
}

// Rota de auth não precisa de sessão prévia
if ($endpoint === 'auth') {
    require_once 'controllers/AuthController.php';
    $controller = new AuthController();
    $controller->processRequest($action);
    exit();
}

// Rota de webhook usa token em vez de sessão
if ($endpoint === 'webhook') {
    $secret = getenv('WEBHOOK_SECRET');
    if (!$secret) {
        http_response_code(503);
        echo json_encode(["status" => "erro", "msg" => "Webhook não configurado."]);
        exit();
    }
    $providedSecret = isset($_SERVER['HTTP_X_WEBHOOK_SECRET']) ? $_SERVER['HTTP_X_WEBHOOK_SECRET'] : '';
    if (!hash_equals($secret, $providedSecret)) {
        http_response_code(401);
        echo json_encode(["status" => "erro", "msg" => "Unauthorized access"]);
        exit();
    }

    if ($action === 'sync_pdf' && !ConciliacaoPdf::ativa()) {
        http_response_code(503);
        echo json_encode(ConciliacaoPdf::indisponivel());
        exit();
    }

    try {
        require_once 'config/Database.php';
        require_once 'controllers/WebhookController.php';
        $controller = new WebhookController();
        $controller->processRequest($action);
    } catch (InvalidArgumentException $e) {
        http_response_code(422);
        echo json_encode(['status' => 'erro', 'msg' => $e->getMessage()]);
    } catch (Throwable $e) {
        error_log('[MBEscala] Webhook Error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['status' => 'erro', 'msg' => 'Falha interna ao processar webhook.']);
    }
    exit();
}

// Todas as demais rotas exigem login
requireLogin();

$method = $_SERVER['REQUEST_METHOD'];
if ($method !== 'GET') {
    requireCsrfToken();
    if (getPerfil() === 'view') {
        http_response_code(403);
        echo json_encode(['status' => 'erro', 'msg' => 'Perfil de consulta não pode alterar dados.']);
        exit();
    }
}
mbRequireExpectedCd();

$rule = mbApiPermissions()[$endpoint][$action] ?? null;
if ($rule === null) {
    http_response_code(404);
    echo json_encode(['status' => 'erro', 'msg' => 'Rota não encontrada.']);
    exit();
}
if (!mbApiAccessAllows($rule, mbAllowedMenu(), getPerfil(), isSuperAdmin())) {
    http_response_code(403);
    echo json_encode(['status' => 'erro', 'msg' => 'Seu acesso não permite esta operação.']);
    exit();
}
if (!in_array($method, $rule['metodos'], true)) {
    http_response_code(405);
    header('Allow: ' . implode(', ', $rule['metodos']));
    echo json_encode(['status' => 'erro', 'msg' => 'Método não permitido.']);
    exit();
}

require_once 'config/Database.php';

$sigla_cd = getSigla();
$perfil   = getPerfil();

try {
    switch ($endpoint) {
        case 'escala':
            if ($action === 'motoristas') {
                require_once 'controllers/MotoristasController.php';
                (new MotoristasController($sigla_cd, $perfil))->processRequest('listar');
                break;
            }
            if ($action === 'veiculos') {
                require_once 'controllers/VeiculosController.php';
                (new VeiculosController($sigla_cd, $perfil))->processRequest('listar');
                break;
            }
            if ($action === 'motoristas_mensal') {
                $stmt = mbAccessDb()->prepare('SELECT id, nome, grupo, dia_folga_semanal, status, posicao_fila
                    FROM motoristas_mbescala WHERE sigla_cd = ? ORDER BY posicao_fila, nome, id');
                $stmt->execute([$sigla_cd]);
                echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE);
                break;
            }
            require_once 'controllers/EscalaController.php';
            $controller = new EscalaController($sigla_cd, $perfil);
            $controller->processRequest($action === 'balanco' ? 'mensal' : $action);
            break;

        case 'planos':
            require_once 'controllers/PlanosController.php';
            (new PlanosController(new PlanoVersoesRepositorio(mbAccessDb(), $sigla_cd)))
                ->processRequest($action, (int) $_SESSION['user_id']);
            break;

        case 'publicacoes':
            require_once 'controllers/PublicacoesController.php';
            (new PublicacoesController(new PublicacaoEscalaRepositorio(mbAccessDb(), $sigla_cd)))
                ->processRequest($action, (int) $_SESSION['user_id']);
            break;

        case 'excecoes':
            if (str_starts_with($action, 'lote_')) {
                require_once 'controllers/ExcecoesLoteController.php';
                (new ExcecoesLoteController(new ExcecoesLoteIntegrado(mbAccessDb(), $sigla_cd)))
                    ->processRequest($action,(int)$_SESSION['user_id']);
                break;
            }
            require_once 'controllers/ExcecoesController.php';
            (new ExcecoesController(new ExcecoesIntegradas(mbAccessDb(), $sigla_cd)))
                ->processRequest($action, (int) $_SESSION['user_id']);
            break;

        case 'jornada':
            require_once 'controllers/JornadaController.php';
            (new JornadaController(new JornadaRepositorio(mbAccessDb(), $sigla_cd)))
                ->processRequest($action, (int) $_SESSION['user_id']);
            break;

        case 'ajudantes':
            require_once 'controllers/AjudantesController.php';
            $controller = new AjudantesController($sigla_cd, $perfil);
            $controller->processRequest($action);
            break;

        case 'configuracao':
            require_once 'controllers/ConfiguracaoController.php';
            $controller = new ConfiguracaoController($sigla_cd, $perfil);
            $controller->processRequest($action);
            break;

        case 'treinamentos':
            require_once 'controllers/TreinamentosController.php';
            $controller = new TreinamentosController($sigla_cd, $perfil);
            $controller->processRequest($action);
            break;

        case 'motoristas':
            require_once 'controllers/MotoristasController.php';
            $controller = new MotoristasController($sigla_cd, $perfil);
            $controller->processRequest($action);
            break;

        case 'rotas':
            require_once 'controllers/RotasController.php';
            $controller = new RotasController($sigla_cd, $perfil);
            $controller->processRequest($action);
            break;

        case 'lojas':
            require_once 'controllers/LojasController.php';
            $controller = new LojasController($sigla_cd, $perfil);
            $controller->processRequest($action);
            break;

        case 'offload':
            require_once 'controllers/OffloadController.php';
            $controller = new OffloadController($sigla_cd, $perfil);
            $controller->processRequest($action);
            break;

        case 'pdf':
            if (!ConciliacaoPdf::ativa()) {
                http_response_code(503);
                echo json_encode(ConciliacaoPdf::indisponivel());
                break;
            }
            require_once 'controllers/PdfController.php';
            $controller = new PdfController($sigla_cd);
            $controller->processRequest($action);
            break;

        case 'ocorrencias':
            require_once 'controllers/OcorrenciasController.php';
            $controller = new OcorrenciasController($sigla_cd, $perfil);
            $controller->processRequest($action);
            break;

        case 'veiculos':
            if ($action === 'rotasDisponiveis' || $action === 'tiposDisponiveis') {
                $sql = $action === 'rotasDisponiveis'
                    ? 'SELECT id FROM rotas_mbescala WHERE sigla_cd = ? ORDER BY id'
                    : 'SELECT id, descricao FROM tipos_veiculo_mbescala WHERE sigla_cd = ? ORDER BY descricao, id';
                $stmt = mbAccessDb()->prepare($sql);
                $stmt->execute([$sigla_cd]);
                echo json_encode($stmt->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE);
                break;
            }
            require_once 'controllers/VeiculosController.php';
            $controller = new VeiculosController($sigla_cd, $perfil);
            $controller->processRequest($action);
            break;

        // Alias: tipos_veiculo agora é servido pelo VeiculosController consolidado
        case 'tipos_veiculo':
            require_once 'controllers/VeiculosController.php';
            $controller = new VeiculosController($sigla_cd, $perfil);
            // Mapeia as actions antigas para as novas (sem quebrar frontend)
            $actionMap = ['listar' => 'listarTipos', 'salvar' => 'salvarTipo', 'excluir' => 'excluirTipo'];
            $controller->processRequest($actionMap[$action] ?? $action);
            break;

        // Alocação e paradas unificadas no VeiculoAlocacaoController
        case 'veiculo_alocacao':
        case 'veiculos_paradas':
        case 'ocorrencias_veiculo':
            require_once 'controllers/VeiculoAlocacaoController.php';
            $controller = new VeiculoAlocacaoController($sigla_cd, $perfil);
            $paradasMap = ['listar' => 'listarParadas', 'salvar' => 'salvarParada',
                'editar' => 'salvarParada', 'excluir' => 'excluirParada'];
            $resolvedAction = $endpoint === 'veiculo_alocacao' ? $action : ($paradasMap[$action] ?? $action);
            if ($resolvedAction === 'excluirParada') {
                $controller->processDelete($resolvedAction);
            } else {
                $controller->processRequest($resolvedAction);
            }
            break;


        case 'atrasos':
            require_once 'controllers/AtrasoController.php';
            $controller = new AtrasoController($sigla_cd, $perfil);
            $controller->processRequest($action);
            break;

        case 'cds':
            echo json_encode(['status' => 'sucesso', 'cds' => $_SESSION['cds_permitidos']]);
            break;


        default:
            http_response_code(404);
            // SECURITY: nao expor nome do endpoint na resposta
            echo json_encode(['status' => 'erro', 'msg' => 'Endpoint nao encontrado.']);
            break;
    }
} catch (InvalidArgumentException $e) {
    http_response_code(422);
    echo json_encode(['status' => 'erro', 'msg' => $e->getMessage()]);
} catch (Throwable $e) {
    http_response_code(500);
    // SECURITY: nunca expor stack trace ou mensagem interna em producao
    $env = getenv('APP_ENV') ?: 'production';
    if ($env === 'development') {
        echo json_encode(['error' => $e->getMessage()]);
    } else {
        error_log('[MBEscala] API Error: ' . $e->getMessage() . ' | URI: ' . $_SERVER['REQUEST_URI']);
        echo json_encode(['status' => 'erro', 'msg' => 'Ocorreu um erro interno. Tente novamente.']);
    }
}
?>
