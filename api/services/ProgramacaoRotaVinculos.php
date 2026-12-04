<?php
declare(strict_types=1);

/** Classifica vínculos que já dependem do cadastro desta rota. */
final class ProgramacaoRotaVinculos
{
    public static function contar($conn, string $idRota, bool $travar = false): array
    {
        // O ID de rota é global. O chamador valida o CD e trava a rota durante a confirmação.
        $stmt = $conn->prepare(
            "SELECT id, (data_escala >= CURDATE() AND status_escala <> 'Cancelada') AS futura_ativa
               FROM escalas_mbescala WHERE id_rota = ?" . ($travar ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$idRota]);
        $resultado = ['futuras' => 0, 'historicas_ou_canceladas' => 0];
        while ($vinculo = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $tipo = (int) $vinculo['futura_ativa'] === 1 ? 'futuras' : 'historicas_ou_canceladas';
            $resultado[$tipo]++;
        }
        return $resultado;
    }
}
