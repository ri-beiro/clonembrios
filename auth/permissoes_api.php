<?php
declare(strict_types=1);

/** Mapa de método, módulo, perfil e capacidade (ação). A identificação do CD pertence à sessão e ao domínio. */
function mbApiPermissions(): array
{
    $read = static fn (string ...$menus): array => [
        'metodos' => ['GET'], 'menus' => $menus, 'perfis' => ['admin', 'operador', 'view'], 'super' => false, 'acao' => 'ler',
    ];
    $readPreview = static fn (string ...$menus): array => [
        'metodos' => ['GET'], 'menus' => $menus, 'perfis' => ['admin', 'operador', 'view'], 'super' => false,
        'acao' => 'propor', 'acoes_aceitas' => ['ler', 'propor'],
    ];
    $write = static fn (string $menu, array $methods = ['POST'], array $profiles = ['admin'], bool $super = false, string $acao = 'editar'): array => [
        'metodos' => $methods, 'menus' => [$menu], 'perfis' => $profiles, 'super' => $super, 'acao' => $acao,
    ];
    $matriz = 'operacao.matriz';
    $previsao = 'operacao.previsao';
    $escalaFrota = 'frota.escala';
    $historicoFrota = 'frota.historico';
    $historico = 'gestao.historico';
    $lojas = 'cadastros.lojas';
    $offload = 'cadastros.tipos_offload';
    $motoristas = 'cadastros.motoristas';
    $rotas = 'cadastros.rotas';
    $veiculos = 'cadastros.veiculos';
    $tipos = 'cadastros.tipos_modulares';
    $config = 'gestao.regras_cd';
    $operadores = ['admin', 'operador'];

    return [
        'escala' => [
            'dashboard' => $read($matriz),
            'sugestao' => $read($matriz),
            'mensal' => $read($historico),
            'balanco' => $read($matriz),
            'motoristas' => $read($matriz),
            'veiculos' => $read($matriz),
            'motoristas_mensal' => $read($historico),
            'previsao' => $read($previsao),
            'sem_veiculo' => $read($escalaFrota),
            'gerar' => $write($matriz, ['POST'], ['admin'], false, 'confirmar'),
            'auto_preencher' => $write($matriz, ['POST'], ['admin'], false, 'confirmar'),
            'resolver' => $write($matriz, ['POST'], $operadores, false, 'confirmar'),
            'alocar' => $write($matriz, ['POST'], $operadores, false, 'confirmar'),
            'editar' => $write($matriz, ['POST'], ['admin'], false, 'editar'),
            'desalocar' => $write($matriz, ['POST'], $operadores, false, 'confirmar'),
            'auto_alocar_veiculos' => $write($matriz, ['POST'], ['admin'], false, 'confirmar'),
            'trocar_veiculo' => $write($matriz, ['POST'], $operadores, false, 'confirmar'),
            'simular' => $write($matriz, ['POST'], ['admin'], false, 'propor'),
            'mover_folga' => $write($matriz, ['POST'], ['admin'], false, 'confirmar'),
        ],
        'planos' => [
            'listar' => $read('operacao.planos'), 'consultar' => $read('operacao.planos'),
            'previa' => $readPreview('operacao.planos'),
            'rascunho' => $write('operacao.planos', ['POST'], ['admin'], false, 'propor'),
            'publicar' => $write('operacao.planos', ['POST'], ['admin'], false, 'publicar'),
        ],
        'publicacoes' => [
            'consultar' => $read($matriz, $historico),
            'previa' => $write($matriz, ['POST'], ['admin'], false, 'propor'),
            'publicar' => $write($matriz, ['POST'], ['admin'], false, 'publicar'),
        ],
        'excecoes' => [
            'previa' => $write($matriz, ['POST'], ['admin'], false, 'propor'),
            'confirmar' => $write($matriz, ['POST'], ['admin'], false, 'confirmar'),
            'lote_eventos' => $write($matriz, ['GET'], ['admin'], false, 'propor'),
            'lote_previa' => $write($matriz, ['POST'], ['admin'], false, 'propor'),
            'lote_confirmar' => $write($matriz, ['POST'], ['admin'], false, 'confirmar'),
        ],
        'jornada' => [
            'listar' => $read($matriz, $historico), 'consultar' => $read($matriz, $historico),
            'simular' => $write($matriz, ['POST'], ['admin'], false, 'propor'),
            'registrar' => $write($matriz, ['POST'], ['admin'], false, 'editar'),
            'aprovar' => $write($matriz, ['POST'], ['admin'], false, 'confirmar'),
            'retificar' => $write($matriz, ['POST'], ['admin'], false, 'retificar'),
        ],
        'ajudantes' => [
            'listar' => $read($matriz), 'salvar' => $write($matriz, ['POST'], ['admin'], false, 'editar'),
            'excluir' => $write($matriz, ['POST', 'DELETE'], ['admin'], false, 'editar'),
        ],
        'configuracao' => [
            'obter' => $read($config), 'salvar' => $write($config, ['POST'], ['admin'], false, 'editar'),
            'regime_previa' => $write($config, ['POST'], ['admin'], false, 'propor'),
            'regime_publicar' => $write($config, ['POST'], ['admin'], false, 'publicar'),
        ],
        'treinamentos' => [
            'listar' => $read($matriz), 'salvar' => $write($matriz, ['POST'], ['admin'], false, 'editar'),
            'remover' => $write($matriz, ['POST'], ['admin'], false, 'editar'),
        ],
        'motoristas' => [
            'listar' => $read($motoristas), 'salvar' => $write($motoristas, ['POST'], ['admin'], false, 'editar'),
            'reordenar' => $write($motoristas, ['POST'], ['admin'], false, 'editar'),
            'excluir' => $write($motoristas, ['DELETE'], ['admin'], false, 'editar'),
        ],
        'rotas' => [
            'listar' => $read($rotas), 'previa_offload' => $readPreview($rotas), 'previa_recalculo' => $readPreview($rotas),
            'previa_offload_lote' => $readPreview($rotas),
            'aplicar_offload_lote' => $write($rotas, ['POST'], ['admin'], false, 'editar'),
            'salvar' => $write($rotas, ['POST'], ['admin'], false, 'editar'),
            'importar_excel' => $write($rotas, ['POST'], ['admin'], false, 'editar'),
            'malha_v9820_fonte' => $write($rotas, ['GET'], ['admin'], false, 'editar'),
            'rascunho_v9820' => $write($rotas, ['GET'], ['admin'], false, 'editar'),
            'regularizar_v9820' => $write($rotas, ['POST'], ['admin'], false, 'editar'),
            'malha_v987_backup' => $write($rotas, ['GET'], ['admin'], false, 'editar'),
            'malha_v987_listar' => $write($rotas, ['GET'], ['admin'], false, 'editar'),
            'malha_v987_registrar' => $write($rotas, ['POST'], ['admin'], false, 'editar'),
            'malha_v987_ativar' => $write($rotas, ['POST'], ['admin'], false, 'editar'),
            'recalcular' => $write($rotas, ['POST'], ['admin'], false, 'editar'),
            'aplicar_offload' => $write($rotas, ['POST'], ['admin'], false, 'editar'),
            'excluir' => $write($rotas, ['DELETE'], ['admin'], false, 'editar'),
        ],
        'lojas' => [
            'listar' => $read($lojas, $offload),
            'referencias_v9820' => $write($lojas, ['GET'], ['admin'], false, 'editar'),
            'salvar_referencia_v9820' => $write($lojas, ['POST'], ['admin'], false, 'editar'),
            'previa' => $write($lojas, ['POST'], ['admin'], false, 'propor'),
            'aplicar' => $write($lojas, ['POST'], ['admin'], false, 'editar'),
        ],
        'offload' => [
            'listar' => $read($offload, $lojas), 'salvar_loja' => $write($offload, ['POST'], ['admin'], false, 'editar'),
            'salvar_regra' => $write($offload, ['POST'], ['admin'], true, 'editar'),
            'previa_cxs' => $write($offload, ['POST'], ['admin'], false, 'propor'),
            'aplicar_cxs' => $write($offload, ['POST'], ['admin'], false, 'editar'),
            'previa_tipos' => $write($offload, ['POST'], ['admin'], false, 'propor'),
            'aplicar_tipos' => $write($offload, ['POST'], ['admin'], false, 'editar'),
        ],
        'pdf' => [
            'upload' => $write($matriz, ['POST'], ['admin'], false, 'propor'),
            'texto' => $write($matriz, ['POST'], ['admin'], false, 'propor'),
            'confirmar' => $write($matriz, ['POST'], ['admin'], false, 'confirmar'),
        ],
        'ocorrencias' => [
            'listar' => $read($matriz), 'salvar' => $write($matriz, ['POST'], ['admin'], false, 'editar'),
            'editar' => $write($matriz, ['POST'], ['admin'], false, 'editar'),
            'excluir' => $write($matriz, ['POST'], ['admin'], false, 'editar'),
            'excluir_periodo' => $write($matriz, ['POST'], ['admin'], false, 'editar'),
        ],
        'veiculos' => [
            'listar' => $read($veiculos), 'listarRotas' => $read($veiculos),
            'rotasDisponiveis' => $read($veiculos), 'tiposDisponiveis' => $read($veiculos),
            'listarTipos' => $read($tipos), 'salvar' => $write($veiculos, ['POST'], ['admin'], false, 'editar'),
            'salvarTipo' => $write($tipos, ['POST'], ['admin'], false, 'editar'),
            'excluir' => $write($veiculos, ['DELETE'], ['admin'], false, 'editar'),
            'excluirTipo' => $write($tipos, ['DELETE'], ['admin'], false, 'editar'),
        ],
        'tipos_veiculo' => [
            'listar' => $read($tipos), 'salvar' => $write($tipos, ['POST'], ['admin'], false, 'editar'),
            'excluir' => $write($tipos, ['DELETE'], ['admin'], false, 'editar'),
            'listarTipos' => $read($tipos), 'salvarTipo' => $write($tipos, ['POST'], ['admin'], false, 'editar'),
            'excluirTipo' => $write($tipos, ['DELETE'], ['admin'], false, 'editar'),
        ],
        'veiculo_alocacao' => [
            'status' => $read($escalaFrota), 'planejamento' => $read($escalaFrota), 'candidatos' => $read($escalaFrota),
            'historico' => $read($historicoFrota), 'historico_auditoria' => $read($historicoFrota),
            'utilizacao' => $read($historicoFrota), 'degradacao' => $read($historicoFrota),
            'listarParadas' => $read($escalaFrota),
            'alocar' => $write($escalaFrota, ['POST'], ['admin'], false, 'confirmar'),
            'semanal_estado' => $write($escalaFrota, ['GET'], ['admin'], false, 'propor'),
            'semanal_previa' => $write($escalaFrota, ['POST'], ['admin'], false, 'propor'),
            'semanal_confirmar' => $write($escalaFrota, ['POST'], ['admin'], false, 'confirmar'),
            'semanal_automatico' => $write($escalaFrota, ['POST'], ['admin'], false, 'confirmar') + ['acoes_obrigatorias'=>['propor','confirmar']],
            'desalocar' => $write($escalaFrota, ['POST'], ['admin'], false, 'confirmar'),
            'trocar_placa' => $write($escalaFrota, ['POST'], ['admin'], false, 'confirmar'),
            'ajuste_tempo' => $write($escalaFrota, ['POST'], ['admin'], false, 'confirmar'),
            'definitiva_previa' => $write($escalaFrota, ['POST'], ['admin'], false, 'propor'),
            'definitiva_confirmar' => $write($escalaFrota, ['POST'], ['admin'], false, 'confirmar') + ['acoes_obrigatorias'=>['propor','confirmar']],
            'definitiva_estado' => $read($escalaFrota),
            'registrar_uso' => $write($escalaFrota, ['POST'], ['admin'], false, 'editar'),
            'salvarParada' => $write($escalaFrota, ['POST'], ['admin'], false, 'editar'),
            'excluirParada' => $write($escalaFrota, ['DELETE'], ['admin'], false, 'editar'),
        ],
        'veiculos_paradas' => [
            'listar' => $read($escalaFrota), 'salvar' => $write($escalaFrota, ['POST'], ['admin'], false, 'editar'),
            'excluir' => $write($escalaFrota, ['DELETE'], ['admin'], false, 'editar'),
            'listarParadas' => $read($escalaFrota), 'salvarParada' => $write($escalaFrota, ['POST'], ['admin'], false, 'editar'),
            'excluirParada' => $write($escalaFrota, ['DELETE'], ['admin'], false, 'editar'),
        ],
        'ocorrencias_veiculo' => [
            'listar' => $read($escalaFrota), 'salvar' => $write($escalaFrota, ['POST'], ['admin'], false, 'editar'),
            'editar' => $write($escalaFrota, ['POST'], ['admin'], false, 'editar'),
            'excluir' => $write($escalaFrota, ['DELETE'], ['admin'], false, 'editar'),
        ],
        'atrasos' => [
            'listar' => $read($matriz), 'historico' => $read($matriz, $historico),
            'registrar' => $write($matriz, ['POST'], ['admin'], false, 'editar'),
            'retificar' => $write($matriz, ['POST'], ['admin'], false, 'retificar'),
        ],
        'cds' => ['' => $read()],
    ];
}

function mbApiAccessAllows(
    array $rule,
    array $allowedMenu,
    string $perfil,
    bool $superadmin,
    ?array $effectiveActionsByMenu = null
): bool {
    if (!in_array($perfil, $rule['perfis'], true) || ($rule['super'] && !$superadmin)) {
        return false;
    }
    if ($rule['menus'] === []) {
        return true;
    }
    $menusConcedidos = array_intersect($rule['menus'], array_keys($allowedMenu));
    if ($menusConcedidos === []) {
        return false;
    }

    $acoesMapa = $effectiveActionsByMenu ?? ($GLOBALS['mb_access_actions'] ?? null);
    if ($acoesMapa === null) {
        return true;
    }

    $tetoPerfil = function_exists('mbProfileAllowedActions')
        ? mbProfileAllowedActions($perfil, $superadmin)
        : ['ler', 'propor', 'confirmar', 'publicar', 'retificar', 'editar', 'exportar'];
    $acoesAceitas = $rule['acoes_aceitas'] ?? [$rule['acao'] ?? 'ler'];
    $acoesAceitasNoTeto = array_intersect($acoesAceitas, $tetoPerfil);
    if ($acoesAceitasNoTeto === []) {
        return false;
    }

    foreach ($menusConcedidos as $menu) {
        $acoesDoMenu = $acoesMapa[$menu] ?? [];
        $obrigatorias = $rule['acoes_obrigatorias'] ?? [];
        if (array_diff($obrigatorias,$acoesDoMenu) !== [] || array_diff($obrigatorias,$tetoPerfil) !== []) continue;
        if (array_intersect($acoesAceitasNoTeto, $acoesDoMenu) !== []) {
            return true;
        }
    }
    return false;
}
