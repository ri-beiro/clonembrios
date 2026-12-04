<?php
declare(strict_types=1);

require_once __DIR__ . '/permissoes.php';

function mbAdminTarget(PDO $pdo, int $id, bool $lock = false): ?array
{
    $stmt = $pdo->prepare('SELECT id, username, sigla_cd, perfil_acesso, is_superadmin
        FROM usuarios_MBEscala WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute([$id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$user) {
        return null;
    }
    $user['perfil_acesso'] ??= 'view';
    $stmt = $pdo->prepare('SELECT chave FROM usuario_menu_permissoes_MBEscala WHERE id_usuario = ? ORDER BY chave');
    $stmt->execute([$id]);
    $user['permissoes'] = $stmt->fetchAll(PDO::FETCH_COLUMN);
    $user['is_superadmin'] = (int) $user['is_superadmin'];
    return $user;
}

function mbAdminFingerprint(array $user): string
{
    return hash('sha256', json_encode($user, JSON_THROW_ON_ERROR));
}

function mbAdminChange(PDO $pdo, int $actorId, string $action, int $id, array $form): ?string
{
    $pdo->beginTransaction();
    try {
        // Serializa modificações de administração e a proteção do último superadmin.
        $state = $pdo->query('SELECT legado_aplicado FROM usuario_menu_controle_MBEscala WHERE id = 1 FOR UPDATE');
        if ((int) $state->fetchColumn() !== 1) {
            throw new DomainException('Migração de permissões pendente.');
        }
        $actor = mbAdminTarget($pdo, $actorId, true);
        if (!$actor || !mbCanAdminUsers($actor['perfil_acesso'], (bool) $actor['is_superadmin'])) {
            throw new DomainException('Sua conta não permite administrar usuários.');
        }
        $before = $id === $actorId ? $actor : ($id > 0 ? mbAdminTarget($pdo, $id, true) : null);
        if ($id > 0 && !$before) {
            throw new DomainException('Usuário não encontrado.');
        }
        if ($action === 'excluir' && $id === $actorId) {
            throw new DomainException('Você não pode excluir seu usuário ativo.');
        }
        if ($action !== 'salvar' && !$before) {
            throw new DomainException('Selecione um usuário válido.');
        }

        $novaSenha = null;
        if ($action === 'salvar') {
            if ($before && !hash_equals(mbAdminFingerprint($before), $form['revisao'])) {
                throw new DomainException('O usuário foi alterado em outra sessão. Reabra a edição para revisar as permissões atuais.');
            }
            $changes = [$form['username'], $form['cds'], $form['perfil'], $form['superadmin']];
            $grants = $form['permissoes'];
            if (mbCanAdminUsers($form['perfil'], (bool) $form['superadmin'])) {
                $grants[] = 'administracao.usuarios';
            }
            if ($before) {
                if (mbCanAdminUsers($before['perfil_acesso'], (bool) $before['is_superadmin'])
                    && !mbCanAdminUsers($form['perfil'], (bool) $form['superadmin'])) {
                    $count = $pdo->query("SELECT COUNT(*) FROM usuarios_MBEscala WHERE is_superadmin = 1 AND perfil_acesso IN ('admin', 'operador')");
                    if ((int) $count->fetchColumn() <= 1) {
                        throw new DomainException('Mantenha ao menos um superadmin com acesso a Sistema e Acessos.');
                    }
                }
                $pdo->prepare('UPDATE usuarios_MBEscala SET username=?, sigla_cd=?, perfil_acesso=?, is_superadmin=? WHERE id=?')
                    ->execute([...$changes, $id]);
                if ($form['senha'] !== '') {
                    $pdo->prepare('UPDATE usuarios_MBEscala SET password_hash=? WHERE id=?')
                        ->execute([password_hash($form['senha'], PASSWORD_DEFAULT), $id]);
                }
            } else {
                $pdo->prepare('INSERT INTO usuarios_MBEscala (username, sigla_cd, perfil_acesso, is_superadmin, password_hash) VALUES (?, ?, ?, ?, ?)')
                    ->execute([...$changes, password_hash($form['senha'], PASSWORD_DEFAULT)]);
                $id = (int) $pdo->lastInsertId();
            }
            if ($grants !== []) {
                $insert = $pdo->prepare("INSERT INTO usuario_menu_permissoes_MBEscala (id_usuario, chave, origem)
                    VALUES (?, ?, 'revisao_admin') ON DUPLICATE KEY UPDATE origem = 'revisao_admin'");
                foreach ($grants as $grant) {
                    $insert->execute([$id, $grant]);
                }
            }
            $revoked = array_diff($before['permissoes'] ?? [], $grants);
            if ($revoked !== []) {
                $delete = $pdo->prepare('DELETE FROM usuario_menu_permissoes_MBEscala WHERE id_usuario = ? AND chave = ?');
                foreach ($revoked as $grant) {
                    $delete->execute([$id, $grant]);
                }
            }
        } elseif ($action === 'excluir') {
            $pdo->prepare('DELETE FROM usuarios_MBEscala WHERE id=?')->execute([$id]);
        } elseif ($action === 'reset') {
            $novaSenha = bin2hex(random_bytes(12));
            $pdo->prepare('UPDATE usuarios_MBEscala SET password_hash=? WHERE id=?')
                ->execute([password_hash($novaSenha, PASSWORD_DEFAULT), $id]);
        } else {
            throw new DomainException('Ação inválida.');
        }

        $after = $action === 'excluir' ? null : mbAdminTarget($pdo, $id);
        $pdo->prepare('INSERT INTO usuario_menu_auditoria_MBEscala (id_usuario, id_ator, acao, antes, depois) VALUES (?, ?, ?, ?, ?)')
            ->execute([$id, $actorId, $action, $before === null ? null : json_encode($before, JSON_THROW_ON_ERROR),
                $after === null ? null : json_encode($after, JSON_THROW_ON_ERROR)]);
        $pdo->commit();
        return $novaSenha;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}
