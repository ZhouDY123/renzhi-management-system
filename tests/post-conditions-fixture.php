<?php
$root=$argv[1]??'';if(!str_contains($root,'post-condition-test-'))throw new RuntimeException('Disposable test root required');
require $root.'/app/bootstrap.php';require_once $root.'/app/post_conditions.php';require_once $root.'/app/score_service.php';$pdo=db();
function expect(bool $condition,string $why): void {if(!$condition)throw new RuntimeException($why);}
function reject(callable $f): void {try{$f();}catch(InvalidArgumentException $e){return;}throw new RuntimeException('Invalid input accepted');}
$mode=$argv[2]??'seed';
if($mode==='inspect'){
 echo json_encode(['results'=>$pdo->query("SELECT r.*,c.name,a.candidate_snapshot FROM result r JOIN answer a ON a.id=r.answer_id JOIN candidate c ON c.id=a.candidate_id WHERE c.name LIKE '岗位条件测试%' ORDER BY r.id")->fetchAll(),'configs'=>$pdo->query('SELECT * FROM post_condition_config')->fetchAll(),'fk'=>$pdo->query('PRAGMA foreign_key_check')->fetchAll()]);exit;
}
$posts=[];
foreach(['甲','乙'] as $n){$pdo->prepare("INSERT INTO post(name,company,q_apply_token) VALUES(?,'本地隔离测试',?)")->execute(['岗位条件测试'.$n,'conditions-'.$n]);$id=(int)$pdo->lastInsertId();$posts[]=$id;
 $pdo->prepare("INSERT INTO question_set(post_id,version,status) VALUES(?,1,'published')")->execute([$id]);$set=(int)$pdo->lastInsertId();
 foreach(['base','post'] as $type)$pdo->prepare("INSERT INTO question_set_item(question_set_id,question_type,question_id,q_type,stem_snapshot,options_snapshot,answer_snapshot,score_snapshot) VALUES(?,?,1,'rating','测试能力','[]','',5)")->execute([$set,$type]);
}
expect(post_condition_groups($pdo,$posts[0])===post_condition_groups($pdo,$posts[1]),'Initial inheritance differs');
$g=['license'=>[['dim_code'=>'license','dim_name'=>'会计资格','tier_label'=>'有','tier_value'=>5],['dim_code'=>'license','dim_name'=>'会计资格','tier_label'=>'无','tier_value'=>5]]];
$g['license'][0]['post_config']=['enabled'=>true,'required'=>true,'must'=>true,'type'=>'choice','accepted'=>['有']];
save_post_conditions($pdo,$posts[0],$g,0);$saved=post_condition_groups($pdo,$posts[0]);
expect(post_condition_record($pdo,$posts[1])===null,'Other post changed');
expect(evaluate_post_qualification(['conditions'=>['license'=>'无']],$saved)['status']==='failed','Failed gate');
expect(evaluate_post_qualification(['conditions'=>['license'=>'有']],$saved)['status']==='passed','Passed gate');
reject(fn()=>validate_document_conditions([],$saved));reject(fn()=>validate_document_conditions(['conditions'=>['license'=>'tampered']],$saved));
reject(fn()=>save_post_conditions($pdo,$posts[0],$g,0));
$bad=$g;$bad['license'][0]['post_config']['accepted']=[];reject(fn()=>save_post_conditions($pdo,$posts[0],$bad,1));
$bad=$g;$bad['license'][0]['dim_name']='年龄';reject(fn()=>save_post_conditions($pdo,$posts[0],$bad,1));
$num=['years'=>[['dim_name'=>'管理年限','tier_label'=>'所有年限','tier_value'=>5,'match_rule'=>'{"min":0}','post_config'=>['type'=>'number','must'=>true,'min'=>3,'max'=>5,'min_inclusive'=>true,'max_inclusive'=>false,'unit'=>'年']]]];
save_post_conditions($pdo,$posts[1],$num,0);$numeric=post_condition_groups($pdo,$posts[1]);
foreach(['2.99'=>false,'3'=>true,'4.99'=>true,'5'=>false] as $v=>$ok)expect((evaluate_post_qualification(['conditions'=>['years'=>(string)$v]],$numeric)['status']==='passed')===$ok,'Numeric boundary '.$v);
$optional=$numeric;$optional['years'][0]['post_config']['must']=false;$optional['years'][0]['post_config']['required']=false;validate_document_conditions([],$optional);
$bad=$num;$bad['years'][0]['match_rule']='{"min":1}';reject(fn()=>save_post_conditions($pdo,$posts[1],$bad,1));
expect(evaluate_post_qualification(['conditions'=>['license'=>'有']],$saved)['status']==='passed','Old snapshot changed');
echo json_encode(['posts'=>$posts,'groups'=>$g,'numeric'=>$numeric]);
