<?php
// Sahte TEB (NestPay) API'si: /fim/api. Durumlar TEB_MOCK_STATE dosyasından okunur (oid → durum).
// Kimlik bilgileri test değerleriyle eşleşmezse "Error" döner. Her çağrı sayılır.
$file=getenv('TEB_MOCK_STATE');
$st=json_decode((string)@file_get_contents($file),true)?:[];
$st['calls']=($st['calls']??0)+1;
header('Content-Type: text/xml; charset=UTF-8');
$save=function() use (&$st,$file){file_put_contents($file,json_encode($st),LOCK_EX);};
if (($_SERVER['REQUEST_URI']??'')!=='/fim/api' || ($st['down']??false)) { $save(); http_response_code(503); echo 'down'; exit; }
$xml=simplexml_load_string((string)($_POST['DATA']??''),SimpleXMLElement::class,LIBXML_NONET);
if (!$xml || (string)$xml->Name!=='apiuser' || (string)$xml->Password!=='Api|Pass\\1' || (string)$xml->ClientId!=='700100000') { $save(); echo '<CC5Response><Response>Error</Response><ProcReturnCode>99</ProcReturnCode><ErrMsg>Yetkisiz</ErrMsg></CC5Response>'; exit; }
$oid=(string)$xml->OrderId; $o=$st['orders'][$oid]??null; $type=(string)$xml->Type;
if ($type==='Void') { $st['voids'][]=$oid; $ok=!($st['voidFails']??false); if($ok&&$o)$st['orders'][$oid]['stat']='V'; $save(); echo '<CC5Response><Response>'.($ok?'Approved':'Declined').'</Response><ProcReturnCode>'.($ok?'00':'99').'</ProcReturnCode></CC5Response>'; exit; }
if ($type==='Credit') { $st['credits'][]=$oid.':'.(string)$xml->Total; $save(); echo '<CC5Response><Response>Approved</Response><ProcReturnCode>00</ProcReturnCode></CC5Response>'; exit; }
$save();
if (!$o) { echo '<CC5Response><Response>Error</Response><ProcReturnCode>99</ProcReturnCode><ErrMsg>No record found for '.htmlspecialchars($oid).'</ErrMsg><Extra></Extra></CC5Response>'; exit; }
if (($o['stat']??'')==='weird') { echo '<CC5Response><Response>Approved</Response><ProcReturnCode>00</ProcReturnCode><Extra><TRANS_STAT>PN</TRANS_STAT></Extra></CC5Response>'; exit; }
echo '<CC5Response><OrderId>'.htmlspecialchars($oid).'</OrderId><Response>Approved</Response><ProcReturnCode>00</ProcReturnCode><TransId>T'.substr(md5($oid),0,8).'</TransId><ErrMsg></ErrMsg><Extra>'
  .'<AUTH_CODE>'.($o['auth']??'P12345').'</AUTH_CODE>'.(($o['flat']??false)?'<TRANS_STAT>'.$o['stat'].'</TRANS_STAT><CAPTURE_AMT>'.$o['amount'].'</CAPTURE_AMT>'
  :'<ORDERSTATUS>ORD_ID:'.htmlspecialchars($oid)."\tCHARGE_TYPE_CD:S\tTRANS_STAT:".$o['stat']."\tCAPTURE_AMT:".$o['amount'].'</ORDERSTATUS>').'</Extra></CC5Response>';
