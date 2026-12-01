<?php
require_once __DIR__.'/condition_form.php';
function post_condition_record(PDO $pdo,int $postId): ?array {
    $st=$pdo->prepare('SELECT * FROM post_condition_config WHERE post_id=?');$st->execute([$postId]);return $st->fetch()?:null;
}
function post_condition_groups(PDO $pdo,int $postId,bool $all=false): array {
    $record=post_condition_record($pdo,$postId);
    $groups=$record?json_decode($record['groups_json'],true,512,JSON_THROW_ON_ERROR):document_condition_groups($pdo);
    return $all?$groups:array_filter($groups,fn($rows)=>($rows[0]['post_config']['enabled']??true));
}
function post_condition_protected(string $code,string $name): bool {
    return (bool)preg_match('/^(age|health|politics|gender|blood_type|marital_status|religion|ethnicity)$/i',$code)
        ||(bool)preg_match('/年龄|周岁|出生|性别|政治|党员|党派|宗教|民族|种族|肤色|健康|慢性病|残疾|血型|婚姻|婚育|怀孕|生育|家庭/u',$name);
}
function post_condition_number(mixed $value,string $label,bool $nullable=false): ?float {
    if($nullable&&($value===null||$value===''))return null;
    if(!is_scalar($value)||!is_numeric($value)||!is_finite((float)$value)||(float)$value<0||(float)$value>1000000)throw new InvalidArgumentException($label.'须为有效非负数');
    return (float)$value;
}
function save_post_conditions(PDO $pdo,int $postId,array $groups,int $revision): void {
    if(!$groups||count($groups)>100)throw new InvalidArgumentException('请配置 1–100 项基本条件');
    $old=post_condition_groups($pdo,$postId,true);$public=document_condition_groups($pdo);$clean=[];$names=[];$max=0;
    foreach($groups as $code=>$rows){
        if(!is_string($code)||!preg_match('/^[a-zA-Z0-9_-]{1,100}$/D',$code)||!is_array($rows)||!$rows||count($rows)>50)throw new InvalidArgumentException('条件格式无效');
        $first=$rows[0];$name=trim((string)($first['dim_name']??''));
        if($name===''||strlen($name)>600||in_array($name,$names,true))throw new InvalidArgumentException('条件名称不能为空、重复或超过 200 字');$names[]=$name;
        $c=$first['post_config']??[];$type=($c['type']??'choice')==='number'?'number':'choice';
        $must=!empty($c['must']);$enabled=(bool)($c['enabled']??true);$required=$must||(bool)($c['required']??true);
        if($must&&(post_condition_protected($code,$name)||post_condition_protected($code,$old[$code][0]['dim_name']??$public[$code][0]['dim_name']??'')))throw new InvalidArgumentException($name.'不能设置自动否决要求，请使用岗位相关的资质、经验和能力');
        $cfg=['enabled'=>$enabled,'required'=>$required,'must'=>$must,'type'=>$type,'accepted'=>array_values((array)($c['accepted']??[])),'min'=>null,'max'=>null,'min_inclusive'=>(bool)($c['min_inclusive']??true),'max_inclusive'=>(bool)($c['max_inclusive']??true),'unit'=>trim((string)($c['unit']??''))];
        if(strlen($cfg['unit'])>30)throw new InvalidArgumentException('单位过长');
        if(array_filter($cfg['accepted'],fn($v)=>!is_string($v)))throw new InvalidArgumentException('合格选项格式错误');
        if($type==='number'){
            $cfg['min']=post_condition_number($c['min']??null,'最低值',true);$cfg['max']=post_condition_number($c['max']??null,'最高值',true);
            if($must&&$cfg['min']===null&&$cfg['max']===null)throw new InvalidArgumentException($name.'必须设置数值达标标准');
            if($cfg['min']!==null&&$cfg['max']!==null&&($cfg['min']>$cfg['max']||($cfg['min']===$cfg['max']&&(!$cfg['min_inclusive']||!$cfg['max_inclusive']))))throw new InvalidArgumentException($name.'的达标区间无效');
        }
        $new=[];$labels=[];$tiers=[];$lastMax=0.0;$rangeStarted=false;
        foreach($rows as $i=>$r){
            $label=trim((string)($r['tier_label']??''));if($label===''||strlen($label)>600||in_array($label,$labels,true))throw new InvalidArgumentException($name.'的选项不能为空或重复');$labels[]=$label;
            $score=post_condition_number($r['tier_value']??null,'分值');
            $rule=['value'=>$label];$match='eq';
            if($type==='number'){
                $bounds=json_decode($r['match_rule']??'{}',true)?:[];$min=post_condition_number($bounds['min']??0,'档位下限');$upper=post_condition_number($bounds['max']??null,'档位上限',true);
                if(($rangeStarted&&$lastMax===null)||$min!==$lastMax||($upper!==null&&$upper<=$min))throw new InvalidArgumentException($name.'的数值评分档位须从 0 开始，按从小到大连续设置，末档不设上限');
                $lastMax=$upper;$rangeStarted=true;$match='range';$rule=['min'=>$min];if($upper!==null)$rule['max']=$upper;
            }
            $q=$first['text_question']['tiers'][$label]??[];$text=trim((string)($q['question']??''));if(strlen($text)>2000)throw new InvalidArgumentException('追问过长');
            if($text!=='')$tiers[$label]=['question'=>$text,'required'=>!empty($q['required'])];
            $new[]=['dim_code'=>$code,'dim_name'=>$name,'category'=>$first['category']??'skills','tier_label'=>$label,'tier_value'=>$score,'match_type'=>$match,'match_rule'=>json_encode($rule,JSON_UNESCAPED_UNICODE),'sort'=>count($clean)*100+$i,'status'=>'published','version'=>$revision+1];
        }
        if($type==='number'&&$lastMax!==null)throw new InvalidArgumentException($name.'最后一个数值评分档位不能设置上限');
        if($type==='choice'&&$must&&(!$cfg['accepted']||array_diff($cfg['accepted'],$labels)))throw new InvalidArgumentException($name.'请至少选择一个有效的合格选项');
        $bonus=[];foreach((array)($first['bonus_options']??[]) as $id=>$b){
            if(!preg_match('/^[a-zA-Z0-9_-]{1,100}$/D',(string)$id))throw new InvalidArgumentException('加分项编号无效');
            $label=trim((string)($b['label']??''));$question=trim((string)($b['question']??''));$score=post_condition_number($b['score']??0,'加分值');
            if($label===''||strlen($label)>600||strlen($question)>2000||$score<=0||$score>50)throw new InvalidArgumentException('加分项须有名称，加分值大于 0 且不超过 50');
            $bonus[$id]=['label'=>$label,'score'=>$score,'question'=>$question,'required'=>!empty($b['required'])];
        }
        $new[0]['post_config']=$cfg;$new[0]['text_question']=['tiers'=>$tiers];$new[0]['bonus_options']=$bonus;
        if($enabled)$max+=max(array_column($new,'tier_value'));$clean[$code]=$new;
    }
    if($max<=0)throw new InvalidArgumentException('请至少启用一项有分值的基本条件');
    $json=json_encode($clean,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    $pdo->beginTransaction();try{
        if($revision===0){$st=$pdo->prepare('INSERT OR IGNORE INTO post_condition_config(post_id,revision,groups_json) VALUES(?,1,?)');$st->execute([$postId,$json]);}
        else{$st=$pdo->prepare("UPDATE post_condition_config SET revision=revision+1,groups_json=?,updated_at=datetime('now','localtime') WHERE post_id=? AND revision=?");$st->execute([$json,$postId,$revision]);}
        if(!$st->rowCount())throw new InvalidArgumentException('岗位条件已被修改，请刷新后重新编辑');
        audit('post_conditions_save','post:'.$postId,['revision'=>$revision+1]);$pdo->commit();
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}
function post_condition_matched(array $rows,mixed $value): ?array {
    if(!is_string($value)||$value==='')return null;
    if(($rows[0]['post_config']['type']??'choice')!=='number'){
        foreach($rows as $r)if($r['tier_label']===$value)return $r;
    }elseif(is_numeric($value)&&is_finite((float)$value)&&(float)$value>=0&&(float)$value<=1000000){
        foreach($rows as $r){$b=json_decode($r['match_rule'],true);if((float)$value>=($b['min']??0)&&(!isset($b['max'])||(float)$value<$b['max']))return $r;}
    }
    return null;
}
function evaluate_post_qualification(array $data,array $groups): array {
    $items=[];$failed=false;
    foreach($groups as $code=>$rows){$c=$rows[0]['post_config']??[];if(empty($c['must']))continue;
        $v=$data['conditions'][$code]??'';if(!post_condition_matched($rows,$v))throw new InvalidArgumentException('请完成必须符合项：'.$rows[0]['dim_name']);
        if(($c['type']??'choice')==='number'){
            $n=(float)$v;$ok=($c['min']===null||($c['min_inclusive']?$n>=$c['min']:$n>$c['min']))&&($c['max']===null||($c['max_inclusive']?$n<=$c['max']:$n<$c['max']));
            $req=($c['min']!==null?($c['min_inclusive']?'≥':'>').$c['min']:'').($c['max']!==null?' '.($c['max_inclusive']?'≤':'<').$c['max']:'').($c['unit']??'');
        }else{$ok=in_array($v,$c['accepted'],true);$req=implode(' / ',$c['accepted']);}
        $items[]=['code'=>$code,'name'=>$rows[0]['dim_name'],'requirement'=>$req,'answer'=>$v.($c['type']==='number'?($c['unit']??''):''),'passed'=>$ok];if(!$ok)$failed=true;
    }
    return ['status'=>$failed?'failed':'passed','items'=>$items];
}
function save_post_qualification(PDO $pdo,int $answerId,array $data,array $groups): void {
    $q=evaluate_post_qualification($data,$groups);$pdo->prepare('UPDATE result SET qualification_status=?,qualification_json=? WHERE answer_id=?')->execute([$q['status'],json_encode($q['items'],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),$answerId]);
}
function render_candidate_qualification_feedback(PDO $pdo,int $answerId,int $postId): void {
    $st=$pdo->prepare('SELECT r.qualification_status,r.qualification_json FROM result r JOIN answer a ON a.id=r.answer_id WHERE a.id=? AND a.post_id=?');$st->execute([$answerId,$postId]);$result=$st->fetch();
    if(!$result||$result['qualification_status']==='legacy')return;
    $items=json_decode($result['qualification_json'],true)?:[];
    if(!$items)return;
    $failed=$result['qualification_status']==='failed';
    ?><section class="candidate-qualification-feedback <?=$failed?'is-failed':'is-passed'?>" role="status"><h3><?=$failed?'暂未符合本岗位基本条件':'符合本岗位基本条件'?></h3><p><?=$failed?'根据本次填写的回答，以下条件未达到岗位要求：':'本次填写的回答符合岗位基本条件，后续安排将结合测评及审核结果通知。'?></p><?php if($failed):?><ul><?php foreach($items as $item):if(!empty($item['passed']))continue;?><li><strong><?=e($item['name'])?></strong><span>岗位要求：<?=e($item['requirement'])?></span><span>您的回答：<?=e($item['answer'])?></span></li><?php endforeach;?></ul><?php endif;?></section><?php
}
function render_post_qualification(PDO $pdo,int $answerId): void {
    $st=$pdo->prepare('SELECT qualification_status,qualification_json FROM result WHERE answer_id=?');$st->execute([$answerId]);$r=$st->fetch();render_post_qualification_data($r?:[]);
}
function render_post_qualification_data(array $r): void {
    if(($r['qualification_status']??'legacy')==='legacy')return;
    $items=json_decode($r['qualification_json'],true)?:[];$failed=$r['qualification_status']==='failed';
    ?><section class="qualification-report"><h3 class="<?=$failed?'qualification-failed':'qualification-passed'?>">岗位资格检查 · <?=$failed?'不合格':'合格'?></h3><p><?=$failed?'必须符合项未达标，不予推荐；测评成绩保留。':'全部必须符合项符合；后续仍按测评分数及审核流程处理。'?></p><?php if(!$items):?><p>本次岗位未设置必须符合项。</p><?php else:?><div class="table-wrap"><table><thead><tr><th>检查项目</th><th>岗位要求</th><th>应聘者回答</th><th>判定</th></tr></thead><tbody><?php foreach($items as $item):?><tr><td><?=e($item['name'])?></td><td><?=e($item['requirement'])?></td><td><?=e($item['answer'])?></td><td><?=$item['passed']?'符合':'不符合'?></td></tr><?php endforeach;?></tbody></table></div><?php endif;?></section><?php
}
