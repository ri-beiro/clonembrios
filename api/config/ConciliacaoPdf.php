<?php
declare(strict_types=1);

/** Integração preservada, desligada por padrão. Não altera estados históricos. */
final class ConciliacaoPdf
{
    public static function ativa(): bool
    {
        return getenv('MBESCALA_CONCILIACAO_PDF') === '1';
    }

    public static function indisponivel(): array
    {
        return ['status' => 'erro', 'codigo' => 'PDF_EM_STANDBY',
            'msg' => 'A conciliação por PDF está temporariamente desativada. Utilize a malha cadastrada.'];
    }
}
