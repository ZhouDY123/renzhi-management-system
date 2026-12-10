<?php
require_once __DIR__.'/post_conditions.php';
function render_post_conditions_admin(PDO $pdo,int $postId): never {
    if(!can('admin','hr')){http_response_code(403);exit('无此操作权限');}
    $st=$pdo->prepare('SELECT * FROM post WHERE id=?');$st->execute([$postId]);$post=$st->fetch();if(!$post){http_response_code(404);exit('岗位不存在');}
    $error='';$groups=post_condition_groups($pdo,$postId,true);$record=post_condition_record($pdo,$postId);$revision=(int)($record['revision']??0);
    if($_SERVER['REQUEST_METHOD']==='POST'){
        check_csrf();$json=str_contains($_SERVER['HTTP_ACCEPT']??'','application/json');if($json){header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: no-store');}try{
            $raw=$_POST['groups_json']??'';if(!is_string($raw)||strlen($raw)>1000000)throw new InvalidArgumentException('配置内容过大');
            $submitted=json_decode($raw,true,512,JSON_THROW_ON_ERROR);if(!is_array($submitted))throw new InvalidArgumentException('条件配置格式错误');
            save_post_conditions($pdo,$postId,$submitted,(int)($_POST['revision']??-1));if($json){echo json_encode(['ok'=>true,'revision'=>(int)($_POST['revision']??0)+1],JSON_UNESCAPED_UNICODE);exit;}flash('本岗位基本条件已独立保存，仅影响后续新开始的测评');redirect('/index.php?page=posts&conditions='.$postId);
        }catch(Throwable $e){$error=$e instanceof InvalidArgumentException?$e->getMessage():'保存失败，请刷新页面或检查配置';if($json){http_response_code(400);echo json_encode(['error'=>$error],JSON_UNESCAPED_UNICODE);exit;}if(isset($submitted)&&is_array($submitted))$groups=$submitted;$revision=(int)($_POST['revision']??$revision);}
    }
    admin_header('岗位基本条件','posts');page_head('岗位管理 / 基本条件',$post['name'].' · 基本条件','初始继承公共模板；保存后仅对本岗位生效，旧答卷不受影响。','<a class="btn secondary" href="?page=posts">返回岗位管理</a>');
    ?><link rel="stylesheet" href="/assets/post-conditions.css?v=<?=asset_mtime('post-conditions.css')?>"><script src="/assets/post-conditions.js?v=<?=asset_mtime('post-conditions.js')?>" defer></script>
    <div class="panel pc-intro"><b><?=$record?'已独立配置 · 版本 '.$record['revision']:'使用公共模板 · 尚未独立保存'?></b><p>必须符合项直接按应聘者填写的答案判断：任一项未达标即不合格，高分和加分不能抵消。选项档位不够精确时，可改为填写准确数值。</p></div>
    <?php if($error):?><div role="alert" class="form-error"><?=e($error)?></div><?php endif;?>
    <form method="post" id="post-conditions-form"><input type="hidden" name="csrf" value="<?=csrf()?>"><input type="hidden" name="revision" value="<?=$revision?>"><input type="hidden" name="groups_json">
    <div class="pc-tools panel"><label>从公共库添加<select id="pc-library"><option value="">选择基本条件</option><?php foreach(document_condition_groups($pdo) as $code=>$rows):?><option value="<?=e($code)?>"><?=e($rows[0]['dim_name'])?></option><?php endforeach;?></select></label><button type="button" class="btn secondary" id="pc-import">添加所选条件</button><button type="button" class="btn secondary" id="pc-new">＋ 新增岗位专用条件</button></div>
    <div id="pc-rows"></div><p id="pc-error" class="form-error" role="alert" hidden></p><div class="pc-save panel"><span>保存后为独立版本；全部修改仅作用于当前岗位。</span><button class="btn primary">保存本岗位基本条件</button></div></form>
    <script type="application/json" id="pc-data"><?=json_encode(['groups'=>$groups,'library'=>document_condition_groups($pdo)],JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?></script>
    <?php admin_footer();exit;
}
