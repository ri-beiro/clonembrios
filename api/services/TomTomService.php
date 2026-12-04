<?php
/**
 * Integracao TomTom desativada — Fase 1 / MBEscala.
 * O MBEscala utiliza DeslocamentoLocalService para consultar KM/minutos
 * sem acesso externo. O historico Git preserva o adaptador anterior para
 * futura reimplementacao controlada.
 *
 * Esta classe e mantida apenas como bloqueio defensivo: mesmo uma chamada
 * residual nao consegue consultar endpoints da TomTom.
 */
final class TomTomService {
    public function __construct($conn) {
        throw new RuntimeException('TomTom desativada nesta versao. Utilize DeslocamentoLocalService.');
    }
}
