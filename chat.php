<?php
/* chat.php v5 —— “艾聊天室”后端（文字 + 图片 + 引用回复 + 1分钟撤回）
   撤回规则：
   - 仅发送者本人可撤回：name+color 与消息完全匹配
   - 以服务器时钟为准，距消息时间 ≤60 秒（客户端改本机时间无效）
   - 撤回 = 内容清空 + recalled 标记（保留占位显示），图片文件同步删除 */
error_reporting(0);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$VER           = 'v5';
$DATA_DIR      = __DIR__ . '/chatdata';
$IMG_DIR       = $DATA_DIR . '/img';
$DATA_FILE     = $DATA_DIR . '/messages.json';
$MAX_MSGS      = 300;
$MAX_IMG       = 2 * 1024 * 1024;
$RECALL_WINDOW = 60;
$IMG_TYPES     = ['image/jpeg'=>'jpg','image/png'=>'png','image/gif'=>'gif','image/webp'=>'webp'];

function out($a){ echo json_encode($a, JSON_UNESCAPED_UNICODE); exit; }
function ensure_dir($p){ if(!is_dir($p)) @mkdir($p, 0755, true); }
function load_msgs(){
global $DATA_FILE;
if(!file_exists($DATA_FILE)) return [];
$j=json_decode(@file_get_contents($DATA_FILE),true);
return is_array($j)?$j:[];
}
function save_msgs($msgs){
global $DATA_FILE;
ensure_dir(dirname($DATA_FILE));
$fp=@fopen($DATA_FILE,'c');
if(!$fp)return false;
flock($fp,LOCK_EX); ftruncate($fp,0);
fwrite($fp,json_encode($msgs,JSON_UNESCAPED_UNICODE));
fflush($fp); flock($fp,LOCK_UN); fclose($fp);
return true;
}
/* 🔬 按真实文件头识别格式（不信任声明类型） */
function sniff_mime($bin){
if(strlen($bin)>=3 && substr($bin,0,3)==="\xFF\xD8\xFF") return 'image/jpeg';
if(strlen($bin)>=8 && substr($bin,0,8)==="\x89PNG\r\n\x1a\n") return 'image/png';
if(strlen($bin)>=3 && substr($bin,0,3)==='GIF') return 'image/gif';
if(strlen($bin)>12 && substr($bin,0,4)==='RIFF' && substr($bin,8,4)==='WEBP') return 'image/webp';
if(strlen($bin)>11 && substr($bin,4,4)==='ftyp'){
$br=strtoupper(substr($bin,8,4));
if(strpos($br,'HEIC')!==false||strpos($br,'HEIX')!==false||strpos($br,'HEVC')!==false||strpos($br,'MIF1')!==false||strpos($br,'MSF1')!==false) return 'image/heic';
if(strpos($br,'AVIF')!==false||strpos($br,'AVIS')!==false) return 'image/avif';
return 'image/heif';
}
return '';
}
function hex_head($bin,$n=16){
$s=substr($bin,0,$n);$o='';
for($i=0;$i<strlen($s);$i++)$o.=sprintf('%02X ',ord($s[$i]));
return trim($o);
}
/* 🖼 保存图片：返回 [路径, 错误信息] */
function save_img($dataurl){
global $IMG_DIR,$IMG_TYPES,$MAX_IMG;
if(!is_string($dataurl)||strlen($dataurl)<20) return ['','图片数据为空或过短'];
$p=strpos($dataurl,';base64,');
if($p===false) return ['','dataURL格式异常：缺少base64段'];
$head=substr($dataurl,0,$p);
if(strpos($head,'data:image/')!==0) return ['','dataURL前缀异常：'.$head];
$b64=substr($dataurl,$p+8);
if($b64==='') return ['','base64内容为空'];
if(strlen($b64)>$MAX_IMG*2) return ['','图片超过2MB限制'];
$bin=base64_decode($b64,true);
if($bin===false||$bin==='') return ['','base64解码失败：数据可能在传输中被改写'];
if(strlen($bin)>$MAX_IMG) return ['','图片解码后超过2MB（'.strlen($bin).'字节）'];
$real=sniff_mime($bin);
if(isset($IMG_TYPES[$real])){
ensure_dir($IMG_DIR);
if(!is_dir($IMG_DIR)) return ['','chatdata/img 目录创建失败：请把 chatdata 目录权限改为 775 或 777'];
$fn='i_'.date('Ymd_His').'_'.substr(md5(uniqid('',true)),0,8).'.'.$IMG_TYPES[$real];
if(@file_put_contents($IMG_DIR.'/'.$fn,$bin)===false){
@chmod($IMG_DIR,0775);
if(@file_put_contents($IMG_DIR.'/'.$fn,$bin)===false){
@chmod($IMG_DIR,0777);
if(@file_put_contents($IMG_DIR.'/'.$fn,$bin)===false){
return ['','图片写入失败：请检查 chatdata/img 目录权限（775/777）或主机磁盘空间'];
}
}
}
return ['chatdata/img/'.$fn,''];
}
if($real==='image/heic') return ['','实际是HEIC格式（iPhone原图/微信收藏图常见），请改存为兼容格式或截图后发送'];
if($real==='image/avif'||$real==='image/heif') return ['','实际是AVIF/HEIF格式，请转换为JPG/PNG后发送'];
return ['','无法识别的文件格式，文件头16字节：'.hex_head($bin)];
}
/* 引用字段：白名单提取 + 逐项校验后入库 */
function norm_quote($q){
$qn=isset($q['name'])?trim((string)$q['name']):'';
if($qn==='') return null;
if(mb_strlen($qn)>12) $qn=mb_substr($qn,0,12);
$qt=isset($q['text'])?trim((string)$q['text']):'';
if(mb_strlen($qt)>200) $qt=mb_substr($qt,0,200);
$qc=isset($q['color'])?(string)$q['color']:'';
if(!preg_match('/^#[0-9a-fA-F]{3,8}$/',$qc)) $qc='#60a5fa';
$qtime=isset($q['time'])?(string)$q['time']:'';
if(!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',$qtime)) return null;
return ['name'=>$qn,'color'=>$qc,'text'=>$qt,'img'=>empty($q['img'])?0:1,'time'=>$qtime];
}

/* GET：拉取消息（附 ?diag=1 自检；now 字段供客户端校准服务器时钟偏差） */
if($_SERVER['REQUEST_METHOD']==='GET'){
if(isset($_GET['diag'])){
ensure_dir($IMG_DIR);
$p1=@file_put_contents($DATA_DIR.'/.__probe','x');
$ok1=($p1!==false); if($ok1)@unlink($DATA_DIR.'/.__probe');
$p2=@file_put_contents($IMG_DIR.'/.__probe','x');
$ok2=($p2!==false); if($ok2)@unlink($IMG_DIR.'/.__probe');
$df=@disk_free_space(__DIR__);
out(['ok'=>true,'ver'=>$VER,'diag'=>[
'script_path'=>__FILE__,
'script_mtime'=>date('Y-m-d H:i:s',@filemtime(__FILE__)),
'php_version'=>PHP_VERSION,
'post_max_size'=>(string)ini_get('post_max_size'),
'open_basedir'=>ini_get('open_basedir')?'（受限：'.ini_get('open_basedir').'）':'（无限制）',
'disk_free_mb'=>$df===false?null:round($df/1048576),
'chatdata'=>['exists'=>is_dir($DATA_DIR),'probe'=>$ok1?'写入成功':'写入失败'],
'img'=>['exists'=>is_dir($IMG_DIR),'probe'=>$ok2?'写入成功':'写入失败'],
'messages_json'=>['exists'=>file_exists($DATA_FILE),'writable'=>file_exists($DATA_FILE)?is_writable($DATA_FILE):false]
]]);
}
$msgs=load_msgs();
out(['ok'=>true,'ver'=>$VER,'room'=>'艾聊天室','now'=>date('Y-m-d H:i:s'),'messages'=>array_slice($msgs,-200)]);
}

/* POST：发送 / 撤回 */
if($_SERVER['REQUEST_METHOD']==='POST'){
$raw=@file_get_contents('php://input');
if($raw===false || trim($raw)===''){
$cl=(int)($_SERVER['CONTENT_LENGTH']??0);
if($cl>0) out(['ok'=>false,'error'=>'['.$VER.'] 请求数据被服务器拒收（'.$cl.' 字节超过 post_max_size 限制）']);
out(['ok'=>false,'error'=>'['.$VER.'] 未收到请求数据']);
}
$in=json_decode($raw,true);
if(!is_array($in)) out(['ok'=>false,'error'=>'['.$VER.'] 数据格式错误']);
$action=(string)($in['action']??'');

/* 🚫 撤回：本人 + 服务器时钟 60 秒内 */
if($action==='recall'){
$name=trim((string)($in['name']??''));
$color=trim((string)($in['color']??''));
$time=(string)($in['time']??'');
if($name==='') out(['ok'=>false,'error'=>'['.$VER.'] 缺少昵称']);
if(!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',$time)) out(['ok'=>false,'error'=>'['.$VER.'] 撤回参数错误']);
$msgs=load_msgs();
for($i=count($msgs)-1;$i>=0;$i--){
$m=$msgs[$i];
if(($m['time']??'')!==$time || ($m['name']??'')!==$name) continue;
if($color!=='' && ($m['color']??'')!==$color) out(['ok'=>false,'error'=>'['.$VER.'] 身份校验失败：只能撤回本人消息']);
if(!empty($m['recalled'])) out(['ok'=>true,'msg'=>$m]);/* 幂等：已撤回直接返回 */
$ts=strtotime($time);
if($ts===false) out(['ok'=>false,'error'=>'['.$VER.'] 时间解析失败']);
if(time()-$ts>$RECALL_WINDOW) out(['ok'=>false,'error'=>'['.$VER.'] 超过1分钟，无法撤回']);
/* 删除对应图片文件，避免孤儿文件 */
if(!empty($m['img']) && is_string($m['img']) && strpos($m['img'],'chatdata/img/')===0){
$pf=__DIR__.'/'.$m['img'];
if(is_file($pf)) @unlink($pf);
}
$m['text']='';
unset($m['img'],$m['quote']);
$m['recalled']=1;
$msgs[$i]=$m;
if(!save_msgs($msgs)) out(['ok'=>false,'error'=>'['.$VER.'] 撤回失败：messages.json 不可写']);
out(['ok'=>true,'msg'=>$m]);
}
out(['ok'=>false,'error'=>'['.$VER.'] 未找到该消息，无法撤回']);
}

if($action!=='send') out(['ok'=>false,'error'=>'['.$VER.'] 未知操作']);

/* 📩 发送 */
$name=trim((string)($in['name']??''));
$color=(string)($in['color']??'#60a5fa');
$text=trim((string)($in['text']??''));
$img=(string)($in['img']??'');
if($name==='') out(['ok'=>false,'error'=>'['.$VER.'] 缺少昵称']);
if(mb_strlen($name)>12) $name=mb_substr($name,0,12);
if(mb_strlen($text)>200) $text=mb_substr($text,0,200);
if(!preg_match('/^#[0-9a-fA-F]{3,8}$/',$color)) $color='#60a5fa';

$quote=(isset($in['quote'])&&is_array($in['quote']))?norm_quote($in['quote']):null;

$imgurl='';$imgErr='';
if($img!==''){ list($imgurl,$imgErr)=save_img($img); }
if($img!=='' && $imgurl==='') out(['ok'=>false,'error'=>'图片保存失败['.$VER.']：'.$imgErr]);
if($text==='' && $imgurl==='') out(['ok'=>false,'error'=>'['.$VER.'] 空消息']);

$msg=['time'=>date('Y-m-d H:i:s'),'name'=>$name,'color'=>$color,'text'=>$text];
if($imgurl!=='') $msg['img']=$imgurl;
if($quote!==null) $msg['quote']=$quote;

$msgs=load_msgs();
$msgs[]=$msg;
if(count($msgs)>$MAX_MSGS) $msgs=array_slice($msgs,-$MAX_MSGS);
if(!save_msgs($msgs)) out(['ok'=>false,'error'=>'['.$VER.'] 消息写入失败：chatdata/messages.json 不可写']);
out(['ok'=>true,'msg'=>$msg]);
}

out(['ok'=>false,'error'=>'['.$VER.'] 不支持的请求方式']);