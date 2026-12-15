<?php
/** Frozen envelope matrix. Fake WP checks do not establish real WP compatibility. */
function envelope_cases() {
    $cases = array();
    $add = function ($name, $raw, $code = null, $id = 7, $calls = 0, $header = '') use (&$cases) {
        $cases[] = array('name'=>$name, 'raw'=>$raw, 'code'=>$code, 'id'=>$id, 'calls'=>$calls, 'header'=>$header);
    };
    $call = '{"jsonrpc":"2.0","id":7,"method":"tools/call","params":{"name":"zz_010_read","arguments":{}}}';
    foreach (array('', '{', '[1,]', '{"x":"'.chr(255).'"}', str_repeat('[',513).'0'.str_repeat(']',513)) as $i=>$raw) $add('parse '.$i,$raw,-32700,null);
    foreach (array('null','false','true','0','-1','1.0','1e0','"x"') as $raw) $add('root '.$raw,$raw,-32600,null);
    $add('numeric object','{"0":{"id":7}}',-32600,null);
    foreach (array('null','false','true','[]','{}','1.0','1e0','1e400','9223372036854775808') as $v) $add('id '.$v,str_replace('"id":7','"id":'.$v,$call),-32600,null);
    foreach (array('0','-1','""','"abc"','9223372036854775807','9007199254740993') as $v) $add('good id '.$v,str_replace('"id":7','"id":'.$v,$call),null,json_decode($v),1);
    $add('omitted version',str_replace('"jsonrpc":"2.0",','',$call),-32600);
    foreach (array('null','false','2','"2"','"1.0"','[]','{}') as $v) $add('version '.$v,str_replace('"jsonrpc":"2.0"','"jsonrpc":'.$v,$call),-32600);
    foreach (array('null','false','true','7','[]','{}','""') as $v) $add('method '.$v,str_replace('"method":"tools/call"','"method":'.$v,$call),-32600);
    $add('method omitted',str_replace('"method":"tools/call",','',$call),-32600);
    foreach (array('result','error') as $key) foreach (array('null','false','{}','0') as $v) $add('mixed '.$key.$v,substr($call,0,-1).',"'.$key.'":'.$v.'}',-32600);
    foreach (array('null','false','true','1','"x"','[]','[1]') as $v) $add('params '.$v,'{"jsonrpc":"2.0","id":7,"method":"tools/call","params":'.$v.'}',-32602);
    foreach (array('',',"params":{}',',"params":{"0":1}') as $p) $add('ping params '.$p,'{"jsonrpc":"2.0","id":7,"method":"ping"'.$p.'}');
    foreach (array('null','[]','{}') as $v) $add('legacy nested '.$v,str_replace('"arguments":{}','"arguments":'.$v,$call),null,7,1);
    $add('nested object preserved',str_replace('"arguments":{}','"arguments":{"nested":{"a":[1,{"x":true}]}}',$call),null,7,1);
    $add('metadata',substr($call,0,-1).',"_meta":{"trace":"synthetic"},"unknown":null}',null,7,1);
    $add('unknown','{"jsonrpc":"2.0","id":7,"method":"unknown"}',-32601);
    $add('initialize','{"jsonrpc":"2.0","id":7,"method":"initialize","params":{"protocolVersion":"2025-11-25"}}');
    $add('list','{"jsonrpc":"2.0","id":7,"method":"tools/list"}');
    foreach (array('{}','{"method":"tools/call","params":null}',str_replace('"id":7,','',$call),'{"id":7,"result":{}}','{"id":7,"method":false,"error":false}','{"id":7,"result":0,"error":false,"params":[]}','{"id":7,"result":0,"params":null}') as $raw) $add('suppressed '.$raw,$raw,'silent');
    $add('response scalar params','{"id":7,"result":0,"params":false}',-32602);
    $add('null response','{"id":7,"result":null}',-32600);
    $add('invalid id response','{"id":null,"result":0}',-32600,null);
    $ping='{"jsonrpc":"2.0","id":7,"method":"ping"}';
    foreach (array('','2024-11-05','2025-06-18','2025-11-25','2026-07-28','bad') as $h) $add('batch header '.$h,'['.$call.']',-32600,null,0,$h);
    $h='2025-03-26';
    $add('batch empty','[]',-32600,null,0,$h);
    foreach (array(1,20) as $n) $add('batch '.$n,'['.implode(',',array_fill(0,$n,$ping)).']',array_fill(0,$n,array(null,7)),7,0,$h);
    $add('batch 21','['.implode(',',array_fill(0,21,$call)).']',-32600,null,0,$h);
    $add('typed mixed','[{},[],null,true,1,"x",[1],'.$ping.','.$call.',{"method":"ping"}]',array(array(-32600,null),array(-32600,null),array(-32600,null),array(-32600,null),array(-32600,null),array(-32600,null),array(null,7),array(null,7)),7,1,$h);
    $add('all notifications','[{},'.str_replace('"id":7,','',$call).']','silent',7,0,$h);
    $add('duplicate last value','{"jsonrpc":"2.0","id":false,"id":7,"method":"ping"}');
    return $cases;
}
function envelope_matches($case, $status, $data, $calls) {
    if ($calls !== $case['calls']) return false;
    if ($case['code'] === 'silent') return $status === 202 && $data === null;
    if ($status !== 200) return false;
    $expected=is_array($case['code'])?$case['code']:array(array($case['code'],$case['id']));
    $items=is_array($case['code'])?$data:array($data);
    if (count($items)!==count($expected)) return false;
    foreach ($items as $i=>$item) {
        if (!array_key_exists('id',$item) || $item['id']!==$expected[$i][1] || $item['jsonrpc']!=='2.0') return false;
        if ($expected[$i][0]===null) { if (!array_key_exists('result',$item) || isset($item['error'])) return false; }
        elseif (!isset($item['error']) || $item['error']['code']!==$expected[$i][0] || array_key_exists('result',$item)) return false;
    }
    return true;
}
if (defined('KAPP_010_CASES_ONLY')) return;
if (isset($argv[1]) && $argv[1]==='--cases') { echo json_encode(array_map(function($c) {$c['raw']=base64_encode($c['raw']);return $c;},envelope_cases())); exit; }
error_reporting(E_ALL);
require dirname(__DIR__).'/harness.php';
a1_simulate_application();
$GLOBALS['envelope_calls']=0;
$GLOBALS['test_filters']['kapp_mcp_tools']=function($tools) {
    $tools['zz_010_read']=Kapp_MCP_Tools::tool('Synthetic read',array('nested'=>array('type'=>'object','additionalProperties'=>true)),array(),function($args) {
        ++$GLOBALS['envelope_calls'];
        return array('synthetic'=>true,'args'=>$args);
    },true,'read'); return $tools; // v0.2 S1: filter tools declare a category.
};
$warnings=array(); set_error_handler(function($n,$s) use (&$warnings) {$warnings[]=$s;return true;});
$bad=0;
foreach(envelope_cases() as $c) {
    $r=new WP_REST_Request(); $r->set_body($c['raw']); $r->set_header('mcp-protocol-version',$c['header']);
    $before=$GLOBALS['envelope_calls']; $reply=Kapp_MCP_Server::handle($r);
    $ok=envelope_matches($c,$reply->status,$reply->data,$GLOBALS['envelope_calls']-$before);
    if ($reply->status===200 && (!isset($reply->headers['Cache-Control']) || $reply->headers['Cache-Control']!=='no-store' || strpos($reply->headers['Content-Type'],'application/json')!==0)) $ok=false;
    if ($c['name']==='nested object preserved') {
        $payload=json_decode($reply->data['result']['content'][0]['text'],true);
        $ok=$ok && $payload['args']===array('nested'=>array('a'=>array(1,array('x'=>true))));
    }
    if (!$ok) ++$bad;
    echo json_encode(array('case'=>$c['name'],'pass'=>$ok,'status'=>$reply->status,'reply'=>$reply->data,'callbacks'=>$GLOBALS['envelope_calls']-$before))."\n";
}
echo json_encode(array('php'=>PHP_VERSION,'cases'=>count(envelope_cases()),'failures'=>$bad,'warnings'=>$warnings))."\n";
exit($bad || count($warnings)?1:0);
