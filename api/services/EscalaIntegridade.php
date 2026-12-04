<?php
/** Invariante de confirmacao da escala: recursos do CD e ajudante quando exigido. */
final class EscalaIntegridade {
    public static function recursosCompletos($idMotorista, $idVeiculo, $idAjudante, bool $exigeAjudante): bool {
        return !empty($idMotorista) && !empty($idVeiculo)
            && (!$exigeAjudante || !empty($idAjudante));
    }

    public static function statusAposRemocao(string $statusAtual, $idMotorista, $idVeiculo, $idAjudante, bool $exigeAjudante): string {
        if ($statusAtual === 'Confirmada' && !self::recursosCompletos($idMotorista, $idVeiculo, $idAjudante, $exigeAjudante)) {
            return 'Extra Pendente';
        }
        return $statusAtual;
    }
}
