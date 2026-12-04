<?php

if (PHP_SAPI !== 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../api/services/ImportacaoRotasGuard.php';
require_once __DIR__ . '/../api/services/ImportacaoInteligenteService.php';
function check05(bool $ok, string $msg): void {
    if (!$ok) throw new RuntimeException('FALHOU: ' . $msg);
    echo 'OK: ' . $msg . "\n";
}
function rota05(): array {
    return ['id'=>'CP273M', 'grupo_exigido'=>'Entrega C', 'dia_semana'=>'Segunda-feira',
        'paradas'=>[
            ['sigla'=>'VHD', 'data'=>'2026-11-09', 'hora'=>'06:00:00','endereco'=>'A'],
            ['sigla'=>'RAS', 'data'=>'2026-11-09', 'hora'=>'10:00:00','endereco'=>'B']]];
}
$origem=rota05();
$atual=[ 'id'=>'CP273M', 'grupo_exigido'=>'Entrega C', 'dia_semana'=>'Segunda-feira',
    'situacao'=>'Inativa', 'is_restrito'=>0, 'duracao_estimada_hs'=>'7.02',
    'paradas_json'=>json_encode($origem['paradas'])];
$atuais=['CP273M'=>$atual];
$novaSemana=rota05();
foreach ($novaSemana['paradas'] as &$parada) $parada['data']='2026-11-16'; unset($parada);
$analise=ImportacaoInteligenteService::analisar([$novaSemana],$atuais);
check05($analise['contagens']['inalteradas']===1, 'Semana alterada nao regrava rota');
check05($analise['contagens']['recalculo']===0, 'Sem recalc quando paradas iguais');
check05($analise['itens']['CP273M']['situacao']==='Inativa','Planilha sem status preserva rota inativa');
$nova=$novaSemana; $nova['situacao']='Ativa';
$analise=ImportacaoInteligenteService::analisar([$nova],$atuais);
check05($analise['itens']['CP273M']['tipo']==='alterada_cadastro','Reativacao explicita detectada');
check05($analise['contagens']['recalculo']===0,'Reativacao nao recalcula duracao');
$nova['situacao']='Inativa'; $nova['dia_semana']='Terca-feira';
$analise=ImportacaoInteligenteService::analisar([$nova],$atuais);
check05($analise['itens']['CP273M']['tipo']==='alterada_cadastro','Mudanca so de dia detectada');
$nova=$novaSemana; $nova['paradas'][1]['sigla']='JVA';
$analise=ImportacaoInteligenteService::analisar([$nova],$atuais);
check05($analise['itens']['CP273M']['tipo']==='alterada_paradas', 'Mudanca de loja detectada');
check05($analise['contagens']['recalculo']===1,'Somente rota com parada mudada e recalculada');
$novissima=$novaSemana; $novissima['id']='NOVO';
$analise=ImportacaoInteligenteService::analisar([$novaSemana,$novissima],$atuais);
check05($analise['contagens']['novas']===1,'Nova rota detectada');
check05($analise['contagens']['inalteradas']===1,'Rota inalterada preservada');
check05($analise['contagens']['recalculo']===1,'Apenas nova rota precisa do cache');
$anterior=$atual; $anterior['situacao']='Ativa';
$analise=ImportacaoInteligenteService::analisar([array_merge($novaSemana,['situacao'=>'Inativa'])], ['CP273M'=>$anterior]);
check05($analise['contagens']['inativadas']===1,'Inativacao explicita contabilizada');
try { ImportacaoInteligenteService::situacaoDestino(['id'=>'X','situacao'=>'Cancelada'],null); $erro=false; }
catch (InvalidArgumentException $e) { $erro=true; }
check05($erro,'Nao aceita status ambiguo');
$token1=ImportacaoInteligenteService::token([$origem],$atuais,[],'CDFT','segredo-csrf');
$token2=ImportacaoInteligenteService::token([$origem],$atuais,[],'CDFT','segredo-csrf');
check05(hash_equals($token1,$token2),'Token estavel para mesma previa');
$alterado=$atuais;$alterado['CP273M']['duracao_estimada_hs']='8.00';
check05(!hash_equals($token1,ImportacaoInteligenteService::token([$origem],$alterado,[],'CDFT','segredo-csrf')),
    'Mudanca concorrente invalida confirmacao');
check05(!hash_equals($token1,ImportacaoInteligenteService::token([$origem],$atuais,[],'CDJD','segredo-csrf')),
    'Token restrito ao CD');
check05(!hash_equals($token1,ImportacaoInteligenteService::token([$origem],$atuais,['X'=>['Y'=>['tempo_minutos'=>40]]],'CDFT','segredo-csrf')),
    'Mudanca no cache invalida confirmacao');
echo "TASK05_IMPORTACAO_INTELIGENTE_OK\n";
