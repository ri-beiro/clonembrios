<?php
if (empty($adminUsuariosAtivo) || !mbHasMenu('administracao.usuarios')) {
    http_response_code(404);
    exit();
}
?>
<section class="admin-wrap" id="sistema-acessos" aria-labelledby="sistema-acessos-titulo">

    <h1 class="page-title" id="sistema-acessos-titulo">Sistema e Acessos</h1>
    <p class="page-sub">Gerencie usuários e acessos do MBEscala</p>

    <?php if ($msg): ?>
        <div class="alert success" role="status"><?= htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') ?>
            <?php if (isset($novaSenha)): ?><code><?= htmlspecialchars($novaSenha, ENT_QUOTES, 'UTF-8') ?></code><?php endif; ?>
        </div>
    <?php endif; ?>
    <?php if ($erro): ?>
        <div class="alert danger" role="alert"><?= htmlspecialchars($erro) ?></div>
    <?php endif; ?>

    <?php if ($schemaReady): ?>
    <div class="admin-card">
        <h3><?= $editando ? 'Editar Usuário' : 'Cadastrar Novo Usuário' ?></h3>
        <form method="POST" action="<?= htmlspecialchars($urlLista, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
            <input type="hidden" name="acao" value="salvar">
            <input type="hidden" name="id" value="<?= $editando ? (int) $editando['id'] : 0 ?>">
            <input type="hidden" name="revisao" value="<?= $editando ? mbAdminFingerprint($editando) : '' ?>">

            <div class="form-row" style="margin-bottom:14px">
                <div class="form-group">
                    <label for="acessos-username">Login de Usuário</label>
                    <input id="acessos-username" type="text" name="username" value="<?= $editando ? htmlspecialchars($editando['username']) : '' ?>" required placeholder="Ex: jsilva">
                </div>
                <div class="form-group">
                    <label for="acessos-senha">Senha <?= $editando ? '<span style="color:var(--status-orange);text-transform:none;font-weight:400">(em branco mantém)</span>' : '' ?></label>
                    <input id="acessos-senha" type="password" name="senha" <?= $editando ? '' : 'required' ?> placeholder="••••••••">
                </div>
                <fieldset class="cd-grants" aria-describedby="acessos-cds-ajuda">
                    <legend>Centros de distribuição</legend>
                    <p class="muted" id="acessos-cds-ajuda">Selecione pelo menos um CD.</p>
                    <div class="cd-grants-grid">
                        <?php $userCds = $editando ? array_map('trim', explode(',', $editando['sigla_cd'])) : []; ?>
                        <?php foreach ($cds as $cd): ?>
                        <label>
                            <input type="checkbox" name="sigla_cd[]" value="<?= htmlspecialchars($cd, ENT_QUOTES, 'UTF-8') ?>"
                                <?= in_array($cd, $userCds, true) ? 'checked' : '' ?>>
                            <?= htmlspecialchars($cd, ENT_QUOTES, 'UTF-8') ?>
                        </label>
                        <?php endforeach; ?>
                    </div>
                </fieldset>
                <div class="form-group">
                    <label for="acessos-perfil">Nível de Acesso</label>
                    <select id="acessos-perfil" name="perfil">
                        <option value="admin" <?= ($editando && $editando['perfil_acesso'] === 'admin') ? 'selected' : '' ?>>Administrador</option>
                        <option value="operador" <?= ($editando && $editando['perfil_acesso'] === 'operador') ? 'selected' : '' ?>>Operador</option>
                        <option value="view"  <?= (!$editando || $editando['perfil_acesso'] === 'view')  ? 'selected' : '' ?>>Visualizador / Leitura</option>
                    </select>
                </div>
            </div>
            
            <div class="superadmin-option" style="display:flex;align-items:center;gap:12px;padding:10px 14px;background:rgba(245,158,11,0.06);border:1px solid rgba(245,158,11,0.2);border-radius:8px;margin-bottom:20px;width:max-content">
                <input type="checkbox" name="is_superadmin" id="chk-superadmin" value="1"
                    style="accent-color:var(--status-orange);width:16px;height:16px;cursor:pointer;flex-shrink:0"
                    <?= ($editando && !empty($editando['is_superadmin'])) ? 'checked' : '' ?>>
                <label for="chk-superadmin" style="margin:0;cursor:pointer;font-weight:600;font-size:12px;color:var(--status-orange)">Superadmin · administra acessos em todos os CDs</label>
            </div>

            <fieldset class="menu-grants">
                <legend>Opções do menu deste usuário</legend>
                <p class="muted">Escolha as telas que este usuário pode abrir. O perfil controla quais ações ele pode executar em cada tela.</p>
                <div class="menu-grants-grid">
                    <?php foreach ($groups as $group => $label): ?>
                    <fieldset class="menu-grants-group" data-permission-group>
                        <legend><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?></legend>
                        <?php if ($group !== 'administracao'): ?>
                        <label class="muted"><input type="checkbox" data-select-group> Selecionar grupo</label>
                        <?php endif; ?>
                        <?php foreach (mbMenuCatalog() as $key => $item): ?>
                            <?php if (($item['grupo'] ?? $item['area']) !== $group) continue; ?>
                            <?php if ($key === 'administracao.usuarios'): ?>
                                <label><input type="checkbox" id="grant-admin-users" disabled <?= !empty($editando['is_superadmin']) && ($editando['perfil_acesso'] ?? '') !== 'view' ? 'checked' : '' ?>>
                                    <?= htmlspecialchars($item['rotulo']) ?> <span class="muted">(recuperação de superadmin)</span></label>
                            <?php else: ?>
                                <label><input type="checkbox" name="permissoes[]" value="<?= htmlspecialchars($key, ENT_QUOTES, 'UTF-8') ?>"
                                    <?= in_array($key, $editando['permissoes'] ?? [], true) ? 'checked' : '' ?>>
                                    <?= htmlspecialchars($item['rotulo'], ENT_QUOTES, 'UTF-8') ?></label>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </fieldset>
                    <?php endforeach; ?>
                </div>
            </fieldset>

            <div style="display:flex; gap:10px">
                <button type="submit" class="btn btn-primary"><?= $editando ? 'Salvar Alterações' : 'Salvar Usuário' ?></button>
                <?php if ($editando): ?>
                <a href="<?= htmlspecialchars($urlLista, ENT_QUOTES, 'UTF-8') ?>" class="btn btn-secondary">Cancelar Edição</a>
                <?php endif; ?>
            </div>
        </form>
    </div>

    <div class="admin-card">
        <h3>Usuários Cadastrados</h3>
        <?php if (empty($usuarios_MBEscala)): ?>
            <div style="text-align:center;padding:32px;color:var(--text-muted);font-size:13px">Nenhum usuário cadastrado.</div>
        <?php else: ?>
        <table class="table-adm">
            <thead><tr><th>Login</th><th>CD</th><th>Nível</th><th>Opções</th><th>Cadastrado em</th><th>Ações</th></tr></thead>
            <tbody>
            <?php foreach ($usuarios_MBEscala as $u): $isMe = (intval($u['id']) === intval($_SESSION['user_id'] ?? 0)); ?>
            <tr style="<?= $isMe ? 'background:rgba(99,102,241,0.05)' : '' ?>">
                <td style="font-weight:600;color:var(--text)">
                    <?= htmlspecialchars($u['username']) ?>
                    <?php if ($isMe): ?><span class="muted" style="margin-left:6px">(você)</span><?php endif; ?>
                </td>
                <td>
                    <?php 
                    $cdsList = array_filter(array_map('trim', explode(',', $u['sigla_cd'])));
                    foreach($cdsList as $c): 
                    ?>
                        <span class="cd-sigla" style="margin-right:4px; display:inline-block; margin-bottom:4px;"><?= htmlspecialchars($c) ?></span>
                    <?php endforeach; ?>
                </td>
                <td>
                    <span class="badge-role <?= $u['perfil_acesso'] === 'admin' ? 'badge-admin' : 'badge-op' ?>"><?= htmlspecialchars($u['perfil_acesso'], ENT_QUOTES, 'UTF-8') ?></span>
                    <?php if ($u['is_superadmin']): ?>
                        <span class="badge-role" style="background:rgba(245,158,11,0.15);color:var(--status-orange);margin-left:4px">Super</span>
                    <?php endif; ?>
                </td>
                <td class="muted"><?= (int) $u['total_permissoes'] ?>
                    <?= $u['legado'] ? ' · revisar legado' : '' ?></td>
                <td class="muted"><?= date('d/m/Y', strtotime($u['created_at'])) ?></td>
                <td>
                    <a href="?editar=<?= (int) $u['id'] ?><?= $pagina > 1 ? '&amp;pagina=' . $pagina : '' ?>" aria-label="Editar usuário <?= htmlspecialchars($u['username'], ENT_QUOTES, 'UTF-8') ?>" class="btn btn-secondary btn-sm" style="padding:4px 8px"><i class="fa-solid fa-pen"></i></a>
                    <?php if (!$isMe): ?>
                    <form method="POST" onsubmit="return confirm('Resetar a senha deste usuário?');" style="display:inline">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                        <input type="hidden" name="acao" value="reset">
                        <input type="hidden" name="id" value="<?= $u['id'] ?>">
                        <button type="submit" class="btn btn-secondary btn-sm" style="padding:4px 8px" title="Resetar Senha"><i class="fa-solid fa-key" style="color:var(--status-orange)"></i></button>
                    </form>
                    <form method="POST" onsubmit="return confirm('Excluir este usuário?');" style="display:inline">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                        <input type="hidden" name="acao" value="excluir">
                        <input type="hidden" name="id" value="<?= $u['id'] ?>">
                        <button type="submit" class="btn btn-secondary btn-sm" style="padding:4px 8px;color:var(--status-red)" title="Excluir"><i class="fa-solid fa-trash"></i></button>
                    </form>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <nav class="mb-data-pager" aria-label="Paginação de usuários">
            <span class="mb-page-count"><?= $offsetUsuarios + 1 ?>–<?= $offsetUsuarios + count($usuarios_MBEscala) ?> de <?= $totalUsuarios ?> usuários</span>
            <?php if ($totalPaginas > 1): ?>
            <div class="mb-page-actions">
                <?php if ($pagina > 1): ?>
                <a class="btn btn-secondary" href="?pagina=<?= $pagina - 1 ?>" rel="prev">Anterior</a>
                <?php endif; ?>
                <span class="mb-page-number">Página <?= $pagina ?> de <?= $totalPaginas ?></span>
                <?php if ($pagina < $totalPaginas): ?>
                <a class="btn btn-secondary" href="?pagina=<?= $pagina + 1 ?>" rel="next">Próxima</a>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </nav>
        <?php endif; ?>
    </div>

    <?php endif; ?>
</section>
<script>
document.querySelectorAll('[data-permission-group]').forEach(group => {
    const select = group.querySelector('[data-select-group]');
    const options = [...group.querySelectorAll('input[name="permissoes[]"]')];
    if (!select) return;
    const update = () => {
        const count = options.filter(option => option.checked).length;
        select.checked = count === options.length;
        select.indeterminate = count > 0 && count < options.length;
    };
    select.addEventListener('change', () => {
        options.forEach(option => { option.checked = select.checked; });
        update();
    });
    options.forEach(option => option.addEventListener('change', update));
    update();
});
const superadmin = document.getElementById('chk-superadmin');
const grant = document.getElementById('grant-admin-users');
if (superadmin && grant) {
    const profile = document.getElementById('acessos-perfil');
    const update = () => { grant.checked = superadmin.checked && profile.value !== 'view'; };
    superadmin.addEventListener('change', update);
    profile.addEventListener('change', update);
}
</script>
