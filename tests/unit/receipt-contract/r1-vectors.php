<?php
// Independent repair vectors extend the original developer suite without changing historic QA.
require __DIR__.'/vectors.php';
$states=['verified'=>'applied','no_op'=>'unchanged','failed'=>'not_applied','partial_failure'=>'partial','recovery_required'=>'unknown','compensated'=>'compensated','storage'=>'applied'];
foreach($states as $status=>$outcome) {
    $status=$status==='storage'?'recovery_required':$status;
    foreach([null,'1','18446744073709551615'] as $locator) {
        $e=example($status,$outcome);$e->receipt->recovery->undo_this_restore=$locator;
        $r=C::validate_receipt($e);
        check('locator lossless '.$status,is_array($r) && json_decode($r['json'])->receipt->recovery->undo_this_restore===$locator);
    }
    foreach([false,true,0,1,1.0,'0','01','-1','18446744073709551616','',[],new stdClass()] as $locator) {
        $e=example($status,$outcome);$e->receipt->recovery->undo_this_restore=$locator;bad('invalid locator '.$status,C::validate_receipt($e));
    }
    foreach([[],['_thumbnail_id'],['_wp_page_template','_thumbnail_id','_thumbnail_id'],['é',"a\0b",'quote"back\\']] as $keys) {
        $e=example($status,$outcome);$e->receipt->recovery->meta_not_written=$keys;
        $r=C::validate_receipt($e);
        if(in_array($status,['verified','no_op'],true) && $keys!==[]) bad('success refuses unwritten keys',$r);
        else check('meta identifiers lossless '.$status,is_array($r) && json_decode($r['json'])->receipt->recovery->meta_not_written===$keys);
    }
    foreach([null,false,true,0,'key',new stdClass(),['a'=> 'key'],[1],array_fill(0,65,'key'),[str_repeat('x',1025)],["\xff"]] as $keys) {
        $e=example($status,$outcome);$e->receipt->recovery->meta_not_written=$keys;bad('invalid key list '.$status,C::validate_receipt($e));
    }
}
// Presence matters even when the present value is null or false.
foreach([null,false,true,0,1,2,'2',2.0,[],new stdClass()] as $raw) foreach([null,false,true,0,1,2,'2',2.0,[],new stdClass()] as $encoded) {
    bad('dual bounds always refused',C::budget(['type'=>'string','max_bytes'=>$raw,'max_encoded_bytes'=>$encoded]));
}
foreach(['max_bytes','max_encoded_bytes'] as $key) foreach([null,false,true,'2',2.0,[],new stdClass(),-1,PHP_INT_MAX] as $v) bad('invalid sole bound',C::budget(['type'=>'string',$key=>$v]));
bad('missing bounds',C::budget(['type'=>'string']));
foreach([0,1,2796202] as $v) check('raw bound boundary',C::budget(['type'=>'string','max_bytes'=>$v])===['maximum_bytes'=>2+6*$v]);
bad('raw arithmetic overflow',C::budget(['type'=>'string','max_bytes'=>2796203]));
foreach([2,3,16777216] as $v) check('encoded bound boundary',C::budget(['type'=>'string','max_encoded_bytes'=>$v])===['maximum_bytes'=>$v]);
foreach([0,1,16777217] as $v) bad('encoded out of range',C::budget(['type'=>'string','max_encoded_bytes'=>$v]));
// Deterministic dynamic properties: escaping, optional keys, list punctuation, unions.
foreach(['',"\0",'"','\\','é','漢',"\n\t",'/'] as $atom) for($count=0;$count<16;$count++) {
    $text=str_repeat($atom,$count);
    $item=['type'=>'string','max_bytes'=>strlen($text)];
    $schema=['type'=>'object','properties'=>['keys'=>['type'=>'list','max_items'=>3,'item'=>$item],'locator'=>['type'=>'union','variants'=>[lit(null),['type'=>'string','max_bytes'=>20]]]],'required'=>['keys'],'additionalProperties'=>false];
    foreach([obj(['keys'=>[$text,$text,$text],'locator'=>'18446744073709551615']),obj(['keys'=>[]]),obj(['keys'=>[$text],'locator'=>null])] as $value) {
        $r=C::encode_strict($value);$b=C::budget($schema);check('dynamic budget dominates actual',is_array($r) && is_array($b) && $r['bytes']<=$b['maximum_bytes']);
    }
}
echo "R1 TOTAL $n assertions including original 254; pure scope only\n";
