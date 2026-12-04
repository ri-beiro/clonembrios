<?php
/**
 * admin_usuarios.php — MBEscala V2.6
 * Gerenciamento de usuários integrado ao shell autenticado.
 */

require_once __DIR__ . '/auth/session.php';
requireLogin();

require_once __DIR__ . '/auth/usuario_acessos.php';

if (!mbHasMenu('administracao.usuarios')) {
    http_response_code(403);
    exit('Sua conta não permite administrar usuários.');
}
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (!in_array($method, ['GET', 'POST'], true)) {
    http_response_code(405);
    header('Allow: GET, POST');
    exit('Método não permitido.');
}

$pdo = mbAccessDb();
$schemaReady = $GLOBALS['mb_menu_schema_ready'];
$msg = $_SESSION['admin_acessos_msg'] ?? '';
unset($_SESSION['admin_acessos_msg']);
$erro = $schemaReady ? '' : 'Migração de permissões pendente. A edição de usuários está bloqueada.';
$cds = require __DIR__ . '/config_cds.php';
$paginaPedida = filter_var($_GET['pagina'] ?? '1', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 1;
$urlLista = 'admin_usuarios.php' . ($paginaPedida > 1 ? '?pagina=' . $paginaPedida : '');
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if ($method === 'POST') {
    $acao = $_POST['acao'] ?? '';
    $id = filter_var($_POST['id'] ?? '0', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    $revisao = $_POST['revisao'] ?? '';
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['csrf_token'], $token)) {
        http_response_code(403);
        $erro = 'Ação inválida (falha de CSRF). Atualize e tente novamente.';
    } elseif ($schemaReady) {
        try {
            if ($id === false || !in_array($acao, ['salvar', 'excluir', 'reset'], true) || !is_string($revisao)) {
                throw new DomainException('Campos inválidos no formulário.');
            }
            $form = ['revisao' => $revisao];
            if ($acao === 'salvar') {
                $username = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
                $senha = $_POST['senha'] ?? '';
                $perfil = $_POST['perfil'] ?? '';
                $superadmin = $_POST['is_superadmin'] ?? '0';
                $selectedCds = $_POST['sigla_cd'] ?? [];
                $selectedGrants = $_POST['permissoes'] ?? [];
                if ($username === '' || strlen($username) > 60) {
                    throw new DomainException('Preencha o usuário com até 60 caracteres.');
                }
                if (!is_string($senha) || (($id === 0 || $senha !== '') && (strlen($senha) < 8 || strlen($senha) > 72)) || str_contains($senha, "\0")) {
                    throw new DomainException('A senha deve ter no mínimo 8 caracteres e no máximo 72 bytes.');
                }
                if (!in_array($perfil, ['admin', 'operador', 'view'], true) || !in_array($superadmin, ['0', '1'], true)
                    || ($perfil === 'view' && $superadmin === '1')) {
                    throw new DomainException('Selecione um perfil válido. Superadmin requer perfil administrador ou operador.');
                }
                if (!is_array($selectedCds) || $selectedCds === [] || array_filter($selectedCds, 'is_string') !== $selectedCds
                    || array_diff($selectedCds, $cds)) {
                    throw new DomainException('Selecione pelo menos um CD válido.');
                }
                if (!is_array($selectedGrants) || array_filter($selectedGrants, 'is_string') !== $selectedGrants) {
                    throw new DomainException('Permissão de menu inválida.');
                }
                foreach ($selectedGrants as $grantItem) {
                    if (!mbIsValidPermissionGrant($grantItem, $selectedCds)) {
                        throw new DomainException('Permissão de menu inválida.');
                    }
                }
                $form += ['username' => $username, 'senha' => $senha, 'perfil' => $perfil,
                    'superadmin' => (int) $superadmin, 'cds' => implode(',', array_unique($selectedCds)),
                    'permissoes' => array_values(array_unique($selectedGrants))];
            }
            $novaSenha = mbAdminChange($pdo, (int) $_SESSION['user_id'], $acao, $id, $form);
            if ($novaSenha === null) {
                $_SESSION['admin_acessos_msg'] = $acao === 'excluir' ? 'Usuário removido.' : ($id > 0 ? 'Usuário e permissões atualizados.' : 'Usuário e permissões cadastrados.');
                $destino = $id === (int) $_SESSION['user_id'] && $form['superadmin'] === 0 ? 'index.php' : $urlLista;
                header('Location: ' . $destino, true, 303);
                exit();
            }
            $msg = 'Senha temporária gerada. Entregue por um canal seguro.';
        } catch (DomainException $e) {
            http_response_code(422);
            $erro = $e->getMessage();
        } catch (Throwable $e) {
            $duplicado = $e instanceof PDOException && ($e->errorInfo[1] ?? null) === 1062;
            http_response_code($duplicado ? 409 : 500);
            $erro = $duplicado ? 'Já existe um usuário com esse login.' : 'Falha no banco de dados. Nenhuma alteração foi confirmada.';
            error_log('[MBEscala/Usuários] Falha na alteração de acesso: ' . get_class($e));
        }
    } else {
        http_response_code(503);
    }
}

$usuarios_MBEscala = [];
$editando = null;
$groups = [
    'operacao' => 'Operação', 'frota' => 'Frota', 'lojas' => 'Cadastros · Lojas',
    'transportes' => 'Cadastros · Transportes', 'gestao' => 'Gestão', 'administracao' => 'Administração',
];
if ($schemaReady) {
    try {
        $porPagina = 25;
        $totalUsuarios = (int) $pdo->query('SELECT COUNT(*) FROM usuarios_MBEscala')->fetchColumn();
        $totalPaginas = max(1, (int) ceil($totalUsuarios / $porPagina));
        $pagina = min($paginaPedida, $totalPaginas);
        $urlLista = 'admin_usuarios.php' . ($pagina > 1 ? '?pagina=' . $pagina : '');
        $offsetUsuarios = ($pagina - 1) * $porPagina;
        $consulta = $pdo->prepare("SELECT u.id, u.username, u.sigla_cd, u.perfil_acesso, u.is_superadmin, u.created_at,
            (SELECT COUNT(*) FROM usuario_menu_permissoes_MBEscala p WHERE p.id_usuario=u.id) AS total_permissoes,
            EXISTS(SELECT 1 FROM usuario_menu_permissoes_MBEscala p WHERE p.id_usuario=u.id AND p.origem='bootstrap_legado') AS legado
            FROM usuarios_MBEscala u ORDER BY u.sigla_cd, u.username, u.id LIMIT ? OFFSET ?");
        $consulta->bindValue(1, $porPagina, PDO::PARAM_INT);
        $consulta->bindValue(2, $offsetUsuarios, PDO::PARAM_INT);
        $consulta->execute();
        $usuarios_MBEscala = $consulta->fetchAll(PDO::FETCH_ASSOC);
        $editId = filter_var($_GET['editar'] ?? ($method === 'POST' && $acao === 'salvar' ? $id : ''), FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]);
        if ($editId !== false) {
            $editando = mbAdminTarget($pdo, $editId);
            if ($editando === null && $erro === '') {
                http_response_code(404);
                $erro = 'Usuário não encontrado.';
            }
        }
    } catch (Throwable $e) {
        http_response_code(503);
        $schemaReady = false;
        $erro = 'Não foi possível carregar os usuários e permissões.';
        error_log('[MBEscala/Usuários] Falha ao consultar acessos: ' . get_class($e));
    }
}

$adminUsuariosAtivo = true;
require __DIR__ . '/index.php';
