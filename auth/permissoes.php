<?php
declare(strict_types=1);

/** Catálogo em ordem de exibição. As chaves são persistidas e independem dos rótulos. */
function mbMenuCatalog(): array
{
    return [
        'operacao.matriz' => ['area' => 'operacao', 'grupo' => 'operacao', 'rota' => 'view-operacao', 'rotulo' => 'Matriz Operacional', 'titulo' => 'Matriz Operacional', 'icone' => 'fa-calendar-check'],
        'operacao.previsao' => ['area' => 'operacao', 'grupo' => 'operacao', 'rota' => 'view-previsao-malha', 'rotulo' => 'Previsão da Malha', 'titulo' => 'Previsão da Malha', 'icone' => 'fa-chart-line'],
        'operacao.planos' => ['area' => 'operacao', 'grupo' => 'operacao', 'rota' => 'view-planos', 'rotulo' => 'Planos de Demanda', 'titulo' => 'Planos de Demanda', 'icone' => 'fa-layer-group'],
        'frota.escala' => ['area' => 'frota', 'grupo' => 'frota', 'rota' => 'view-gantt-veiculos', 'rotulo' => 'Escala da Frota', 'titulo' => 'Escala da Frota', 'icone' => 'fa-calendar-check'],
        'frota.historico' => ['area' => 'frota', 'grupo' => 'frota', 'rota' => 'view-historico-veiculos', 'rotulo' => 'Histórico da Frota', 'titulo' => 'Histórico da Frota', 'icone' => 'fa-calendar-days'],
        'cadastros.lojas' => ['area' => 'cadastros', 'grupo' => 'lojas', 'rota' => 'view-lojas', 'rotulo' => 'Cadastro de Lojas', 'titulo' => 'Cadastro de Lojas', 'icone' => 'fa-shop'],
        'cadastros.tipos_offload' => ['area' => 'cadastros', 'grupo' => 'lojas', 'rota' => 'view-lojas-offload', 'rotulo' => 'Tipos e Offload', 'titulo' => 'Tipos de Loja e Offload', 'icone' => 'fa-box-open'],
        'cadastros.motoristas' => ['area' => 'cadastros', 'grupo' => 'transportes', 'rota' => 'view-motoristas', 'rotulo' => 'Base de Motoristas', 'titulo' => 'Base de Motoristas', 'icone' => 'fa-users'],
        'cadastros.rotas' => ['area' => 'cadastros', 'grupo' => 'transportes', 'rota' => 'view-rotas', 'rotulo' => 'Malha de Rotas', 'titulo' => 'Malha de Rotas', 'icone' => 'fa-route'],
        'cadastros.veiculos' => ['area' => 'cadastros', 'grupo' => 'transportes', 'rota' => 'view-veiculos', 'rotulo' => 'Frota de Veículos', 'titulo' => 'Frota de Veículos', 'icone' => 'fa-truck-moving'],
        'cadastros.tipos_modulares' => ['area' => 'cadastros', 'grupo' => 'transportes', 'rota' => 'view-tipos-veiculo', 'rotulo' => 'Tipos Modulares', 'titulo' => 'Tipos Modulares', 'icone' => 'fa-layer-group'],
        'gestao.historico' => ['area' => 'gestao', 'grupo' => null, 'rota' => 'view-historico', 'rotulo' => 'Histórico Mensal', 'titulo' => 'Histórico Mensal', 'icone' => 'fa-calendar-days'],
        'gestao.regras_cd' => ['area' => 'gestao', 'grupo' => null, 'rota' => 'view-configuracoes', 'rotulo' => 'Regras do CD', 'titulo' => 'Regras do CD', 'icone' => 'fa-sliders'],
        'administracao.usuarios' => ['area' => 'administracao', 'grupo' => null, 'rota' => 'admin_usuarios.php', 'rotulo' => 'Sistema e Acessos', 'titulo' => 'Sistema e Acessos', 'icone' => 'fa-users-gear'],
    ];
}

/** Catálogo canônico de ações por módulo. O perfil do usuário atua sempre como teto máximo. */
function mbActionCatalog(): array
{
    return [
        'ler' => ['rotulo' => 'Ler e Consultar'],
        'propor' => ['rotulo' => 'Propor, Prévia e Rascunho'],
        'confirmar' => ['rotulo' => 'Confirmar e Alocar'],
        'publicar' => ['rotulo' => 'Publicar Versão ou Regime'],
        'retificar' => ['rotulo' => 'Retificar Histórico e Jornada'],
        'editar' => ['rotulo' => 'Criar, Editar e Excluir Cadastros'],
        'exportar' => ['rotulo' => 'Exportar Dados'],
        'administrar' => ['rotulo' => 'Administrar Usuários e Acessos'],
    ];
}

/** Teto máximo de ações permitido pelo perfil e flag superadmin. Concessões no banco nunca ultrapassam este teto. */
function mbProfileAllowedActions(string $perfil, bool $superadmin = false): array
{
    $acoes = match ($perfil) {
        'admin' => ['ler', 'propor', 'confirmar', 'publicar', 'retificar', 'editar', 'exportar'],
        'operador' => ['ler', 'propor', 'confirmar', 'exportar'],
        'view' => ['ler', 'exportar'],
        default => ['ler'],
    };
    if (mbCanAdminUsers($perfil, $superadmin)) {
        $acoes[] = 'administrar';
    }
    return $acoes;
}

/**
 * Interpreta uma chave de concessão persistida:
 * - "menu" (ex.: "operacao.planos") -> todos os CDs do usuário e todas as ações dentro do teto do perfil
 * - "menu:acao" (ex.: "operacao.planos:propor") -> todos os CDs do usuário para a ação específica
 * - "CD:menu" (ex.: "CDFT:operacao.planos") -> CD específico e todas as ações dentro do teto do perfil
 * - "CD:menu:acao" (ex.: "CDFT:operacao.planos:publicar") -> CD específico, menu específico e ação específica
 */
function mbParsePermissionGrant(string $grant): ?array
{
    $menus = mbMenuCatalog();
    $acoes = mbActionCatalog();
    if (isset($menus[$grant])) {
        return ['cd' => null, 'menu' => $grant, 'acao' => null];
    }
    $partes = explode(':', $grant);
    if (count($partes) === 2) {
        [$p0, $p1] = $partes;
        if (isset($menus[$p0]) && isset($acoes[$p1])) {
            return ['cd' => null, 'menu' => $p0, 'acao' => $p1];
        }
        if (preg_match('/\A[A-Z0-9]{2,10}\z/', $p0) && isset($menus[$p1])) {
            return ['cd' => $p0, 'menu' => $p1, 'acao' => null];
        }
        return null;
    }
    if (count($partes) === 3) {
        [$cd, $menu, $acao] = $partes;
        if (preg_match('/\A[A-Z0-9]{2,10}\z/', $cd) && isset($menus[$menu]) && isset($acoes[$acao])) {
            return ['cd' => $cd, 'menu' => $menu, 'acao' => $acao];
        }
    }
    return null;
}

function mbIsValidPermissionGrant(string $grant, array $validCds = []): bool
{
    $parsed = mbParsePermissionGrant($grant);
    if ($parsed === null || $parsed['menu'] === 'administracao.usuarios' || $parsed['acao'] === 'administrar') {
        return false;
    }
    if ($parsed['cd'] !== null && $validCds !== [] && !in_array($parsed['cd'], $validCds, true)) {
        return false;
    }
    return true;
}

/**
 * Calcula o mapa menu => lista de ações efetivas do usuário para o CD ativo,
 * aplicando sempre o perfil como teto intransponível.
 */
function mbUserEffectiveActionsForCd(array $grants, string $perfil, bool $superadmin = false, ?string $activeCd = null): array
{
    $teto = mbProfileAllowedActions($perfil, $superadmin);
    $acoesOperacionaisTeto = array_values(array_filter($teto, static fn (string $a): bool => $a !== 'administrar'));
    $porMenu = [];

    foreach ($grants as $grant) {
        if (!is_string($grant)) continue;
        $parsed = mbParsePermissionGrant($grant);
        if ($parsed === null || $parsed['menu'] === 'administracao.usuarios') continue;
        if ($activeCd !== null && $parsed['cd'] !== null && $parsed['cd'] !== $activeCd) continue;

        $menu = $parsed['menu'];
        if ($parsed['acao'] === null) {
            foreach ($acoesOperacionaisTeto as $ac) {
                $porMenu[$menu][$ac] = true;
            }
        } elseif (in_array($parsed['acao'], $acoesOperacionaisTeto, true)) {
            $porMenu[$menu][$parsed['acao']] = true;
        }
    }

    if (mbCanAdminUsers($perfil, $superadmin)) {
        $porMenu['administracao.usuarios'] = ['ler' => true, 'administrar' => true];
    }

    $resultado = [];
    foreach (array_keys(mbMenuCatalog()) as $menuKey) {
        if (!empty($porMenu[$menuKey])) {
            $resultado[$menuKey] = array_keys($porMenu[$menuKey]);
        }
    }
    return $resultado;
}

function mbMenuForAccess(array $grants, string $perfil, bool $superadmin, ?string $activeCd = null): array
{
    $acoesPorMenu = mbUserEffectiveActionsForCd($grants, $perfil, $superadmin, $activeCd);
    $chaves = array_fill_keys(array_keys($acoesPorMenu), true);
    unset($chaves['administracao.usuarios']);
    if (mbCanAdminUsers($perfil, $superadmin)) {
        $chaves['administracao.usuarios'] = true;
    }
    $visiveis = mbMenusVisiveisAmbiente();
    if ($visiveis !== null) {
        $chaves = array_intersect_key($chaves, array_flip($visiveis));
    }
    return array_intersect_key(mbMenuCatalog(), $chaves);
}

/**
 * Ambiente de teste: MBESCALA_MENUS_VISIVEIS limita os menus (e as APIs ligadas a eles)
 * a uma lista de chaves do catálogo, separadas por vírgula. Vazio = sem restrição.
 */
function mbMenusVisiveisAmbiente(): ?array
{
    $valor = trim((string) getenv('MBESCALA_MENUS_VISIVEIS'));
    if ($valor === '') {
        return null;
    }
    return array_values(array_filter(array_map('trim', explode(',', $valor)), 'strlen'));
}

function mbCanAdminUsers(string $perfil, bool $superadmin): bool
{
    return $superadmin && in_array($perfil, ['admin', 'operador'], true);
}

function mbAllowedMenu(): array
{
    return $GLOBALS['mb_access_menu'] ?? [];
}

function mbAllowedActions(): array
{
    return $GLOBALS['mb_access_actions'] ?? [];
}

function mbHasMenu(string $chave): bool
{
    return isset(mbAllowedMenu()[$chave]);
}

function mbHasAction(string $menu, string $acao): bool
{
    if (!mbHasMenu($menu)) return false;
    $acoes = mbAllowedActions();
    if (!isset($acoes[$menu])) return true;
    return in_array($acao, $acoes[$menu], true);
}

function mbHasView(string $rota): bool
{
    return in_array($rota, array_column(mbAllowedMenu(), 'rota'), true);
}

function mbAccessDb(): PDO
{
    require_once __DIR__ . '/../api/config/Database.php';
    static $pdo = null;
    return $pdo ??= (new Database())->getConnection();
}

/** Revalidação por requisição. O conteúdo da sessão não concede o direito de acesso. */
function mbLoadUserAccess(PDO $pdo, int $id, ?string $activeCd = null): ?array
{
    $columns = 'SELECT u.id, u.username, u.sigla_cd, u.perfil_acesso, u.is_superadmin';
    try {
        $stmt = $pdo->prepare($columns . ', p.chave, c.legado_aplicado FROM usuarios_mbescala u
            LEFT JOIN usuario_menu_controle_mbescala c ON c.id = 1
            LEFT JOIN usuario_menu_permissoes_mbescala p ON p.id_usuario = u.id AND c.legado_aplicado = 1
            WHERE u.id = ?');
        $stmt->execute([$id]);
    } catch (PDOException $e) {
        if (($e->errorInfo[1] ?? null) !== 1146) {
            throw $e;
        }
        $stmt = $pdo->prepare($columns . ' FROM usuarios_mbescala u WHERE u.id = ?');
        $stmt->execute([$id]);
    }
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) {
        return null;
    }
    $user = $rows[0];
    $user['perfil_acesso'] ??= 'view';
    $grants = array_values(array_filter(array_column($rows, 'chave'), 'is_string'));
    $cdContexto = $activeCd ?? ($_SESSION['sigla_cd'] ?? null);
    $cdEfetivo = is_string($cdContexto) && $cdContexto !== '' ? $cdContexto : null;
    $user['grants_raw'] = $grants;
    $user['acoes_por_menu'] = mbUserEffectiveActionsForCd($grants, (string) $user['perfil_acesso'], (bool) $user['is_superadmin'], $cdEfetivo);
    $user['menu'] = mbMenuForAccess($grants, (string) $user['perfil_acesso'], (bool) $user['is_superadmin'], $cdEfetivo);
    $user['schema_permissoes_pronto'] = (int) ($user['legado_aplicado'] ?? 0) === 1;
    return $user;
}

function mbAllowedCds(array $user): array
{
    $catalog = require __DIR__ . '/../config_cds.php';
    if (!empty($user['is_superadmin'])) {
        return $catalog; // O papel já representa autorização de recuperação em todos os CDs configurados.
    }
    $assigned = array_map('trim', explode(',', (string) $user['sigla_cd']));
    return array_values(array_intersect($assigned, $catalog));
}
