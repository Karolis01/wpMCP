<?php
// Explicit-loader pure tests. This stub supplies only the WP_Error value API.
class WP_Error {
    public $code;
    public $message;
    public function __construct($code, $message) { $this->code=$code; $this->message=$message; }
}
require __DIR__.'/../../../kapp-mcp/includes/core/class-kapp-mcp-receipt-contract-v1.php';
class_alias('Kapp_MCP_Receipt_Contract_V1', 'C');
$n=0;
function check($name,$condition) { global $n; ++$n; echo ($condition?'PASS ':'FAIL ').$name."\n"; if (!$condition) exit(1); }
function bad($name,$v) { check($name,$v instanceof WP_Error && $v->code==='invalid_input' && $v->message==='Invalid receipt contract value.'); }
function obj($v) { return (object)$v; }
function example($status='verified',$outcome='applied') {
    $rev=str_repeat('b',64);
    $after=in_array($status,['no_op','failed','compensated'],true)?$rev:str_repeat('c',64);
    $v=$status==='partial_failure'?'failed':($outcome==='unknown'?'unknown':'passed');
    $success=in_array($status,['verified','no_op'],true);
    $r=obj(['schema_version'=>1,'operation_id'=>str_repeat('a',32),'status'=>$status,'outcome'=>$outcome,
        'target'=>obj(['kind'=>'post','id'=>'18446744073709551615','creation_operation_id'=>null]),
        'before_revision'=>$rev,'after_revision'=>$outcome==='unknown'?null:$after,
        'changed_fields'=>in_array($status,['failed','no_op'],true)?[]:['title'],
        'warnings'=>[], 'undo_available'=>false,
        'undo_scope'=>obj(['fields'=>[],'limitations'=>['No automatic undo.'],'conflicts'=>[],'external_effects'=>[]]),
        'verification'=>obj(['status'=>$v,'fields'=>['title'],'before_revision'=>$rev,'after_revision'=>$outcome==='unknown'?null:$after]),
        'recovery'=>obj(['snapshot_id'=>null,'template_snapshot_id'=>null,'post_snapshot_id'=>null,'undo_this_restore'=>null,'created_id'=>null,'meta_not_written'=>[],'failed_fields'=>[],'instructions'=>['Inspect state before retry.']]),
        'cache'=>obj(['status'=>'not_run','scope'=>[]]),'extensions'=>new stdClass()]);
    return obj(['isError'=>!$success,'receipt'=>$r,'error'=>$success?null:obj(['code'=>$status==='recovery_required'?'recovery_required':($status==='partial_failure'?'partial_failure':'write_failed'),'message'=>'Inspect state before retry.']),'result_withheld'=>null]);
}
function branches($schema) { return array_fill_keys(['verified','no_op','failed','partial_failure','unknown','applied_storage_failure','compensated'],$schema); }
function lit($v) { return ['type'=>'literal','value'=>$v]; }
$matrix=['verified'=>'applied','no_op'=>'unchanged','failed'=>'not_applied','partial_failure'=>'partial','recovery_required'=>'unknown','compensated'=>'compensated'];
foreach($matrix as $s=>$o) {
    $e=example($s,$o); $encoded=C::validate_receipt($e);
    check('branch '.$s,is_array($encoded) && $encoded===C::encode_strict($e));
    check('known branch budget '.$s,C::budget(lit($e))['maximum_bytes']===$encoded['bytes']);
    $e->isError=!$e->isError; bad('inverted error '.$s,C::validate_receipt($e));
}
check('applied storage failure',is_array(C::validate_receipt(example('recovery_required','applied'))));
foreach(['verified','no_op','failed','partial_failure','recovery_required','compensated','completed'] as $s) {
    foreach(['applied','unchanged','not_applied','partial','unknown','compensated','completed'] as $o) {
        if ((isset($matrix[$s]) && $matrix[$s]===$o) || ($s==='recovery_required' && $o==='applied')) continue;
        bad('contradictory '.$s.'/'.$o,C::validate_receipt(example($s,$o)));
    }
}
foreach(array_keys(get_object_vars(example()->receipt)) as $key) { $e=example(); unset($e->receipt->$key); bad('missing '.$key,C::validate_receipt($e)); }
foreach(['root','target','verification','recovery','cache','undo_scope'] as $key) { $e=example(); if($key==='root') $e->extra=1; else $e->receipt->$key->extra=1; bad('extra '.$key,C::validate_receipt($e)); }
foreach(['0','01','18446744073709551616',1,1.0,null] as $id) { $e=example(); $e->receipt->target->id=$id; bad('invalid decimal '.gettype($id),C::validate_receipt($e)); }
foreach(['1','18446744073709551615'] as $id) { $e=example(); $e->receipt->target->id=$id; check('uint64 accepted',is_array(C::validate_receipt($e))); }
$e=example('recovery_required','unknown'); $e->receipt->target->id=null; $e->receipt->target->creation_operation_id=str_repeat('a',32); $e->receipt->before_revision=null; $e->receipt->verification->before_revision=null; check('unresolved creation',is_array(C::validate_receipt($e)));
$e=example(); $e->receipt->verification->status='unknown'; bad('unverified success',C::validate_receipt($e));
$e=example(); $e->receipt->verification->after_revision=null; bad('revision mismatch',C::validate_receipt($e));
$e=example('no_op','unchanged'); $e->receipt->changed_fields=['title']; bad('no op changes',C::validate_receipt($e));
$e=example(); $e->receipt->cache->status='failed'; bad('cache failure requires warning',C::validate_receipt($e));
$e->receipt->warnings=[obj(['code'=>'cache_failed','message'=>'Cache failed.','data'=>['é',"\0",'"\\']])]; check('structured warning',is_array(C::validate_receipt($e)));
$e->receipt->extensions=obj(['kapp.inline.v1'=>obj(['schema_version'=>1,'tokens'=>[obj(['name'=>'synthetic_token','value'=>str_repeat('x',5000)])]])]);
$r=C::validate_receipt($e); check('mandatory token preserved',is_array($r) && json_decode($r['json'])->receipt->extensions->{'kapp.inline.v1'}->tokens[0]->value===str_repeat('x',5000));
check('mandatory token refuses',C::admit(branches(lit($e)),2048)['fits']===false);
$e->receipt->extensions->{'kapp.inline.v1'}->schema_version=2; bad('extension version',C::validate_receipt($e));
$e->receipt->extensions=obj(['unknown.v1'=>new stdClass()]); bad('unknown namespace',C::validate_receipt($e));
foreach(['unicode'=>['é','22c3a922'],'nul'=>["\0",'225c753030303022'],'quote'=>['"','225c2222'],'slash'=>['/','222f22'],'backslash'=>['\\','225c5c22']] as $name=>$v) check('gold '.$name,bin2hex(C::encode_strict($v[0])['json'])===$v[1]);
check('empty containers',C::encode_strict([])['json']==='[]' && C::encode_strict(new stdClass())['json']==='{}');
check('null zero false',C::encode_strict([null,0,false])['json']==='[null,0,false]');
foreach([NAN,INF,1.25,"\xff",STDOUT,['key'=>1],obj(['0'=>'x'])] as $v) bad('unsupported '.gettype($v),C::encode_strict($v));
class Magic implements JsonSerializable { public static $calls=0; public function jsonSerialize(): array { ++self::$calls; return []; } public function __toString(){ ++self::$calls; return ''; } }
bad('opaque no magic',C::encode_strict(new Magic())); check('zero magic',Magic::$calls===0);
$o=new stdClass(); $o->self=$o; bad('object cycle',C::encode_strict($o));
$a=[]; $a[]=&$a; bad('list cycle',C::encode_strict($a));
bad('node exhaustion',C::encode_strict(array_fill(0,4097,0)));
$a=null; for($i=0;$i<34;$i++) $a=[$a]; bad('depth exhaustion',C::encode_strict($a));
$original=example(); $copy=C::validate_receipt($original); $original->receipt->changed_fields[]='mutated'; check('immutable JSON result',!strpos($copy['json'],'mutated'));
// Original independently reviewed legacy capacity object; NOT relabeled receipt v1.
$token=''; for($i=0;$i<48;$i++) $token.=hash('sha256','synthetic-capacity-vector-'.$i);
$legacy=obj(['operation_id'=>'synthetic-operation','status'=>'recovery_required','outcome'=>'unknown','target'=>obj(['id'=>91]),'before_revision'=>'synthetic-before','after_revision'=>null,'changed_fields'=>['title'],'warnings'=>['Inspect state before retry; recovery needs the complete token.'],'undo_available'=>false,'undo_scope'=>'manual recovery','verification'=>obj(['status'=>'unknown']),'recovery_token'=>$token]);
check('original exact 3452',C::encode_strict($legacy)['bytes']===3452);
foreach([2048=>false,3451=>false,3452=>true] as $limit=>$fits) { $r=C::admit(branches(lit($legacy)),$limit); check('legacy boundary '.$limit,$r===['maximum_required_bytes'=>3452,'fits'=>$fits]); }
bad('legacy not v1',C::validate_receipt($legacy));
$wrapped=obj(['error'=>obj(['code'=>'recovery_required','message'=>'Inspect state before retry.','receipt'=>$legacy])]);
check('wrapper exceeds exact boundary',C::admit(branches(lit($wrapped)),3452)['fits']===false);
foreach([64,'2048',2048.0,null,16777217] as $limit) bad('invalid limit',C::admit(branches(lit(null)),$limit));
$b=branches(lit(null)); unset($b['unknown']); bad('missing branch',C::admit($b,2048));
$schema=['type'=>'object','properties'=>['message'=>['type'=>'string','max_bytes'=>3],'optional'=>['type'=>'list','max_items'=>2,'item'=>['type'=>'bool']]],'required'=>['message'],'additionalProperties'=>false];
check('object/list upper bound',C::budget($schema)['maximum_bytes']===57);
foreach(["\0\1\2",'éx','"\\x'] as $s) check('conservative escaped string',C::budget(['type'=>'string','max_bytes'=>strlen($s)])['maximum_bytes']>=C::encode_strict($s)['bytes']);
foreach([['type'=>'null'],['type'=>'bool'],['type'=>'int','min'=>-100,'max'=>5],['type'=>'string','max_encoded_bytes'=>42],['type'=>'union','variants'=>[lit(false),lit('é')]]] as $i=>$s) check('finite schema '.$i,C::budget($s)['maximum_bytes']===[4,5,4,42,5][$i]);
foreach([
 ['type'=>'string'],['type'=>'string','max_bytes'=>-1],['type'=>'string','max_bytes'=>1,'max_encoded_bytes'=>4],['type'=>'string','max_bytes'=>PHP_INT_MAX],['type'=>'int','min'=>5,'max'=>4],['type'=>'int','min'=>0.0,'max'=>4],['type'=>'list','max_items'=>4097,'item'=>lit(null)],['type'=>'list','max_items'=>4096,'item'=>['type'=>'string','max_encoded_bytes'=>16777216]],['type'=>'union','variants'=>[]],['type'=>'callback','value'=>'strlen'],['type'=>'null','unknown'=>true],['type'=>'object','properties'=>[],'required'=>['absent'],'additionalProperties'=>false]
] as $s) bad('invalid schema',C::budget($s));
$cycle=['type'=>'union']; $cycle['variants']=[&$cycle]; bad('cyclic schema',C::budget($cycle));
$s=lit(null); for($i=0;$i<26;$i++) $s=['type'=>'list','max_items'=>0,'item'=>$s]; bad('schema depth',C::budget($s));
// Complete finite envelope combinations, including optional markers and cache failures.
$cases=[];
foreach (array_merge($matrix,['storage'=>'applied']) as $state=>$outcome) {
    $status=$state==='storage'?'recovery_required':$state;
    $maxSchema=[];
    foreach (['passed','failed','not_run','unknown'] as $cache) {
        foreach ([false,true] as $withheld) {
            $e=example($status,$outcome);
            $e->receipt->cache->status=$cache;
            if($cache==='failed') $e->receipt->warnings=[obj(['code'=>'cache_failed','message'=>'Cache failed.','data'=>['é',"\0"]])];
            if($withheld) $e->result_withheld=obj(['reason'=>'optional_result_omitted','limit'=>2048]);
            $r=C::validate_receipt($e); check('finite '.$state.'/'.$cache.'/'.(int)$withheld,is_array($r));
            $maxSchema[]=lit($e);
        }
    }
    $cases[$state==='storage'?'applied_storage_failure':($state==='recovery_required'?'unknown':$state)]=['type'=>'union','variants'=>$maxSchema];
}
$decision=C::admit($cases,2048); check('all finite branches fit',is_array($decision) && $decision['fits']);
foreach(['target','verification','recovery','cache','undo_scope'] as $container) {
    foreach(array_keys(get_object_vars(example()->receipt->$container)) as $key) {
        $e=example(); unset($e->receipt->$container->$key); bad('nested missing '.$container.'/'.$key,C::validate_receipt($e));
    }
}
$e=example(); $e->receipt->schema_version=2; bad('core version',C::validate_receipt($e));
$e=example(); $e->receipt->changed_fields=[]; bad('verified without change',C::validate_receipt($e));
$e=example(); $e->receipt->recovery->meta_not_written=['_thumbnail_id']; bad('success missing meta',C::validate_receipt($e));
$e=example(); $e->receipt->undo_available=true; bad('undo without fields',C::validate_receipt($e));
$e=example('recovery_required','unknown'); $e->receipt->undo_available=true; bad('unknown automatic undo',C::validate_receipt($e));
$e=example(); $e->receipt->target->creation_operation_id=str_repeat('c',32); bad('creation op mismatch',C::validate_receipt($e));
$s=['type'=>'union','variants'=>array_fill(0,64,['type'=>'union','variants'=>array_fill(0,64,lit(null))])]; bad('schema node exhaustion',C::budget($s));
check('exact encoded cap',C::budget(['type'=>'string','max_encoded_bytes'=>16777216])['maximum_bytes']===16777216);
bad('encoded cap overflow',C::budget(['type'=>'string','max_encoded_bytes'=>16777217]));
check('dynamic zero list',C::budget(['type'=>'list','max_items'=>0,'item'=>lit(null)])['maximum_bytes']===2);
$schema=['type'=>'object','properties'=>['a'=>['type'=>'string','max_bytes'=>3],'b'=>['type'=>'bool']],'required'=>['a'],'additionalProperties'=>false];
foreach(["\0\1\2",'éx','"\\x'] as $text) foreach([false,true] as $b) {
    $e=obj(['a'=>$text,'b'=>$b]); check('dynamic actual within proven bound',C::encode_strict($e)['bytes']<=C::budget($schema)['maximum_bytes']);
}
$e=example(); $e->receipt->after_revision=$e->receipt->before_revision; $e->receipt->verification->after_revision=$e->receipt->before_revision; bad('applied identical revision',C::validate_receipt($e));
$e=example(); $e->receipt->target->creation_operation_id=$e->receipt->operation_id; bad('creation nonnull before',C::validate_receipt($e));
$e->receipt->before_revision=null; $e->receipt->verification->before_revision=null; bad('creation missing created id',C::validate_receipt($e));
$e->receipt->recovery->created_id=$e->receipt->target->id; check('resolved creation',is_array(C::validate_receipt($e)));
echo "TOTAL $n assertions; pure scope only\n";
