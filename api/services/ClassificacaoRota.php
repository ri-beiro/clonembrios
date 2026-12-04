<?php
require_once __DIR__ . "/MotoristaElegibilidade.php";
/** Correspondencia operacional informada pela operacao; sem alterar grupos existentes. */
final class ClassificacaoRota {
    public const TERCEIRO = 'MOD-AVI-FT';
    private const MAPA = [
        'MBR-TRU-JD' => 'Entrega C', 'MBR-TRU-FT' => 'Entrega C',
        'MBR-CAR-FT' => 'Carreteiros', 'MBR-TOC-FT' => 'Entrega C',
        'TRI-VAN-FT-R' => 'Entrega C', 'MBR-VUC-FT' => 'Entrega C',
        'MBR-VLE-FT' => 'Entrega C', 'MBR-3/4-FT' => 'Entrega C',
    ];
    public static function terceirizada(array $rota): bool {
        return strtoupper(trim((string)($rota['grupo_exigido'] ?? ''))) === self::TERCEIRO;
    }
    public static function normalizar(array $rota): array {
        if (!isset($rota['grupo_exigido']) || !is_string($rota['grupo_exigido'])) return $rota;
        $codigo = strtoupper(trim($rota['grupo_exigido']));
        if (in_array($codigo, ['CARRETEIROS OU ENTREGA C', 'ENTREGA C OU CARRETEIROS'], true)) {
            $rota['grupo_exigido'] = MotoristaElegibilidade::GRUPO_FLEXIVEL;
        } elseif ($codigo === self::TERCEIRO) {
            $rota['grupo_exigido'] = self::TERCEIRO;
            $rota['situacao'] = 'Inativa';
        } elseif (isset(self::MAPA[$codigo])) {
            $rota['grupo_exigido'] = self::MAPA[$codigo];
        }
        return $rota;
    }
}
