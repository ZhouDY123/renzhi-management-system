<?php
require __DIR__.'/../app/self_assessment.php';
// Load the existing choice scoring helpers without starting a web request.
$source=file_get_contents(__DIR__.'/../public/h5.php');
$start=strpos($source,'function normalize_answer_option(');
$end=strpos($source,'function recalc_h5_result(',$start);
eval(substr($source,$start,$end-$start));
function check($value,$message){if(!$value)throw new RuntimeException($message);}
foreach(['single','multi','rating'] as $type){
    [$kind,$options,$answer]=professional_question_fields(['q_type'=>$type,'options'=>'["甲，乙","丙","丁"]','answer'=>$type==='multi'?'甲，乙|丙':'甲，乙']);
    $q=['q_type'=>$kind,'options'=>$options,'answer'=>$answer,'score'=>10,'scope'=>'post'];
    $loaded=self_assessment_questions([$q])[0];check($loaded['q_type']===$type,'Type lost');
    $value=$type==='rating'?'比较符合':($type==='multi'?['甲，乙','丙']:'甲，乙');
    check(assessment_question_score($q,$value)===($type==='rating'?7.5:10.0),'Correct score');
    if($type==='multi'){
        check(assessment_question_score($q,['丙'])===5.0,'Partial score');
        check(assessment_question_score($q,['丙','丁'])===0.0,'Wrong choice score');
    }
}
foreach([
 ['q_type'=>'bad'],['q_type'=>'single','options'=>'["甲"]','answer'=>'甲'],
 ['q_type'=>'multi','options'=>'["甲","甲"]','answer'=>'甲'],
 ['q_type'=>'single','options'=>'["甲","乙"]','answer'=>'丙']
] as $bad){try{professional_question_fields($bad);throw new RuntimeException('Invalid config accepted');}catch(InvalidArgumentException $e){}}
$q=['q_type'=>'single','options'=>'["甲","乙"]','answer'=>'甲','score'=>10];
foreach(['', ['甲'], '篡改'] as $bad){try{assessment_question_score($q,$bad);throw new RuntimeException('Invalid response accepted');}catch(InvalidArgumentException $e){}}
echo "PASS: mixed types, correct/partial/incorrect scoring, invalid configuration and responses\n";
