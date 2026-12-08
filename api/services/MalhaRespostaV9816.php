<?php
declare(strict_types=1);
/** Envelope exclusivo dos endpoints de revisão. Não altera nem repete transações. */
final class MalhaRespostaV9816 {
    public static function normalizar(string $body,int $status,string $ref,bool $fatal=false):array {
        if(!$fatal){
            try{
                $v=json_decode($body,true,512,JSON_THROW_ON_ERROR);
                if(is_array($v)&&!array_is_list($v))return ['status'=>$status,'body'=>$body,'invalida'=>false];
            }catch(JsonException $e){}
        }
        // Nunca retornar HTML, warnings, SQL ou dados internos ao navegador.
        return ['status'=>$status>=400?$status:500,'body'=>json_encode(['status'=>'erro','codigo'=>'MALHA_RESPOSTA_INTERROMPIDA','msg'=>'Resposta da revisão interrompida. Consulte o estado persistido antes de retomar.','referencia'=>$ref],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),'invalida'=>true];
    }
    public static function iniciar():void {
        $ref=bin2hex(random_bytes(8));
        $inicio=hrtime(true);
        ini_set('display_errors','0');
        ini_set('log_errors','1');
        header('X-MBEscala-Request-ID: '.$ref);
        ob_start(static function(string $body,int $phase)use($ref,$inicio):string{
            $last=error_get_last();
            $fatal=$last!==null&&in_array($last['type'],[E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR,E_USER_ERROR,E_RECOVERABLE_ERROR],true);
            $status=http_response_code()?:200;
            $r=self::normalizar($body,$status,$ref,$fatal);
            // Log pequeno e correlacionável, sem corpo da requisição/resposta.
            error_log('[MBEscala/V9816] resposta ref='.$ref.' http='.$r['status'].' bytes='.strlen($body).' invalida='.(int)$r['invalida'].' fatal='.($fatal?(int)$last['type']:0).' ms='.(int)round((hrtime(true)-$inicio)/1e6));
            if($r['invalida']){
                if(!headers_sent()){http_response_code($r['status']);header('Content-Type: application/json; charset=UTF-8');}
            }
            return $r['body'];
        });
    }
}
