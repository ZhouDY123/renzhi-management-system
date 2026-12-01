<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Shanghai');
session_name('renzhi_session');
session_set_cookie_params(['httponly'=>true,'secure'=>(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off'),'samesite'=>'Lax','path'=>'/']);
session_start();

const ROOT_PATH = __DIR__ . '/..';
$documentRoot = realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
$projectRoot = realpath(ROOT_PATH);
// 当站点根目录直接指向项目目录时，数据库必须放到 Web 根目录外，避免被静态下载。
define('DB_PATH', $documentRoot !== false && $projectRoot !== false && rtrim($documentRoot, DIRECTORY_SEPARATOR) === rtrim($projectRoot, DIRECTORY_SEPARATOR)
    ? rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . '/renzhi-recruit-sandbox/app.db'
    : ROOT_PATH . '/data/app.db');

function db(): PDO {
    static $pdo;
    if ($pdo instanceof PDO) return $pdo;
    if (!is_dir(dirname(DB_PATH))) mkdir(dirname(DB_PATH), 0775, true);
    $pdo = new PDO('sqlite:' . DB_PATH, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA foreign_keys=ON; PRAGMA busy_timeout=5000; PRAGMA journal_mode=WAL;');
    return $pdo;
}

function public_base_url(): string {
    $configured = rtrim((string)getenv('RENZHI_PUBLIC_BASE_URL'), '/');
    if ($configured !== '') return $configured;
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if ($host === '' || preg_match('/^(127\.0\.0\.1|localhost)(:\d+)?$/i', $host)) {
        $address = gethostbyname(gethostname());
        $port = (string)parse_url('http://'.($host ?: '127.0.0.1:8080'), PHP_URL_PORT);
        $host = $address !== gethostname() ? $address.($port !== '' ? ':'.$port : '') : '127.0.0.1:8080';
    }
    return $scheme.'://'.$host;
}

function migrate(): void {
    $pdo = db();
    $pdo->exec(file_get_contents(ROOT_PATH . '/migrations/001_init.sql'));
    upgrade_schema($pdo);
    if ((int)$pdo->query('SELECT COUNT(*) FROM user')->fetchColumn() === 0) seed($pdo);
    if ((int)$pdo->query('SELECT COUNT(*) FROM scoring_standard')->fetchColumn() === 0) seed_catalog($pdo);
    // Empty question banks are intentional; do not recreate demo questions.
}

function upgrade_schema(PDO $pdo): void {
    $pdo->exec("UPDATE user SET status=0 WHERE role='leader' AND status<>0");
    $columns=[
        'question_base'=>['post_id INTEGER REFERENCES post(id)'],
        'user'=>['company TEXT','job_title TEXT'],
        'candidate'=>['age INTEGER','school_name TEXT','health TEXT','politics TEXT','group_co_years INTEGER DEFAULT 0','group_co_mgmt INTEGER DEFAULT 0','listed_co_years INTEGER DEFAULT 0','listed_co_mgmt INTEGER DEFAULT 0','private_co_years INTEGER DEFAULT 0','private_co_mgmt INTEGER DEFAULT 0','work_bg TEXT','computer_skill TEXT','language TEXT','custom_values TEXT','intent_post_id INTEGER'],
        'answer'=>["post_snapshot TEXT NOT NULL DEFAULT '{}'",'question_set_id INTEGER NOT NULL DEFAULT 0','assessment_registration_id INTEGER'],
        'result'=>["qualification_status TEXT NOT NULL DEFAULT 'legacy'","qualification_json TEXT NOT NULL DEFAULT '[]'",'standard_version INTEGER NOT NULL DEFAULT 1',"weight_snapshot TEXT NOT NULL DEFAULT '{\"basic_conditions\":50,\"basic_quality\":25,\"professional\":25}'"],
        'question_set_item'=>['q_type TEXT','stem_snapshot TEXT','options_snapshot TEXT','answer_snapshot TEXT','score_snapshot REAL'],
        'interview_score'=>['detail_json TEXT', 'total_score REAL', 'strengths TEXT', 'risks TEXT', 'development TEXT', 'recommendation TEXT', 'salary_range TEXT', 'available_date TEXT'],
        'interview_score_draft'=>['detail_json TEXT', 'total_score REAL', 'strengths TEXT', 'risks TEXT', 'development TEXT', 'recommendation TEXT', 'salary_range TEXT', 'available_date TEXT'],
        'interview_session'=>['feedback_token TEXT'],
        'interview_feedback'=>["responses TEXT NOT NULL DEFAULT '{}'"]
    ];
    foreach($columns as $table=>$defs){$existing=array_column($pdo->query('PRAGMA table_info('.$table.')')->fetchAll(),'name');foreach($defs as $def){$name=strtok($def,' ');if(!in_array($name,$existing,true))$pdo->exec('ALTER TABLE '.$table.' ADD COLUMN '.$def);}}
    $pdo->exec("CREATE TABLE IF NOT EXISTS post_condition_config(post_id INTEGER PRIMARY KEY REFERENCES post(id) ON DELETE CASCADE,revision INTEGER NOT NULL,groups_json TEXT NOT NULL,updated_at TEXT NOT NULL DEFAULT (datetime('now','localtime')))");
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_question_base_post ON question_base(post_id,group_type,status)');
    $pdo->exec("UPDATE interview_session SET feedback_token=lower(hex(randomblob(16))) WHERE COALESCE(feedback_token,'')=''");
    $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_interview_session_feedback_token ON interview_session(feedback_token)');
    // 同一岗位同一天可安排不同时间的多个场次，已完成或已取消场次也必须保留历史。
    $sessionSql=(string)$pdo->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='interview_session'")->fetchColumn();
    if($sessionSql!==''&&preg_match('/UNIQUE\s*\(\s*post_id\s*,\s*interview_date\s*\)/i',$sessionSql)){
        $foreignKeys=(int)$pdo->query('PRAGMA foreign_keys')->fetchColumn();
        $pdo->exec('PRAGMA foreign_keys=OFF');
        try{
            $newSessionSql=preg_replace("~CREATE TABLE interview_session\\s*\\(~i",'CREATE TABLE interview_session_rebuild (',$sessionSql,1);
            $newSessionSql=preg_replace("~,?\\s*UNIQUE\\s*\\(\\s*post_id\\s*,\\s*interview_date\\s*\\)\\s*~i",'',$newSessionSql,1);
            $columns=array_column($pdo->query('PRAGMA table_info(interview_session)')->fetchAll(),'name');$names=implode(',',array_map(fn($name)=>'"'.$name.'"',$columns));
            $pdo->beginTransaction();$pdo->exec('DROP TRIGGER IF EXISTS interview_score_auto_complete');$pdo->exec($newSessionSql);$pdo->exec('INSERT INTO interview_session_rebuild('.$names.') SELECT '.$names.' FROM interview_session');$pdo->exec('DROP TABLE interview_session');$pdo->exec('ALTER TABLE interview_session_rebuild RENAME TO interview_session');$pdo->commit();
            $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_interview_session_feedback_token ON interview_session(feedback_token)');
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}finally{if($foreignKeys)$pdo->exec('PRAGMA foreign_keys=ON');}
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS interview_feedback (id INTEGER PRIMARY KEY AUTOINCREMENT, session_id INTEGER NOT NULL, candidate_id INTEGER NOT NULL, overall_score INTEGER NOT NULL, arrangement_score INTEGER NOT NULL, interviewer_score INTEGER NOT NULL, comment TEXT, responses TEXT NOT NULL DEFAULT '{}', submitted_at TEXT NOT NULL DEFAULT (datetime('now','localtime')), FOREIGN KEY(session_id) REFERENCES interview_session(id), FOREIGN KEY(candidate_id) REFERENCES candidate(id), UNIQUE(session_id,candidate_id))");
    // 同一人才可有多次测评答卷；保留历史答卷，不能再以 candidate_id 唯一限制。
    $answerSql=(string)$pdo->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='answer'")->fetchColumn();
    if($answerSql!==''&&str_contains($answerSql,'candidate_id INTEGER NOT NULL UNIQUE')){
        $foreignKeys=(int)$pdo->query('PRAGMA foreign_keys')->fetchColumn();
        $pdo->exec('PRAGMA foreign_keys=OFF');
        try{
            $newAnswerSql=preg_replace('/CREATE TABLE answer\\s*\\(/i','CREATE TABLE answer_rebuild (',$answerSql,1);
            $newAnswerSql=str_replace('candidate_id INTEGER NOT NULL UNIQUE','candidate_id INTEGER NOT NULL',$newAnswerSql);
            $columns=array_column($pdo->query('PRAGMA table_info(answer)')->fetchAll(),'name');$names=implode(',',array_map(fn($name)=>'"'.$name.'"',$columns));
            $pdo->beginTransaction();$pdo->exec($newAnswerSql);$pdo->exec('INSERT INTO answer_rebuild('.$names.') SELECT '.$names.' FROM answer');$pdo->exec('DROP TABLE answer');$pdo->exec('ALTER TABLE answer_rebuild RENAME TO answer');$pdo->commit();
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}finally{if($foreignKeys)$pdo->exec('PRAGMA foreign_keys=ON');}
    }
    // 测评登记按批次保留，同一人才可重新测评；历史记录不覆盖。
    $registrationSql=(string)$pdo->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='interview_pre_register'")->fetchColumn();
    if($registrationSql!==''&&str_contains($registrationSql,'candidate_id INTEGER NOT NULL UNIQUE')){
        $pdo->beginTransaction();
        try{
            $pdo->exec('DROP INDEX IF EXISTS idx_interview_pre_register_post');
            $pdo->exec('ALTER TABLE interview_pre_register RENAME TO interview_pre_register_legacy');
            $pdo->exec("CREATE TABLE interview_pre_register (id INTEGER PRIMARY KEY AUTOINCREMENT, candidate_id INTEGER NOT NULL, post_id INTEGER NOT NULL, answer_id INTEGER, status TEXT NOT NULL DEFAULT 'registered', created_by INTEGER, created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')), FOREIGN KEY(candidate_id) REFERENCES candidate(id), FOREIGN KEY(post_id) REFERENCES post(id), FOREIGN KEY(answer_id) REFERENCES answer(id), FOREIGN KEY(created_by) REFERENCES user(id))");
            $pdo->exec('INSERT INTO interview_pre_register(id,candidate_id,post_id,status,created_by,created_at) SELECT id,candidate_id,post_id,status,created_by,created_at FROM interview_pre_register_legacy');
            $pdo->exec('DROP TABLE interview_pre_register_legacy');
            $pdo->commit();
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
    // 同一人才可重新登记或登记多个岗位，不能再以手机号唯一限制预登记记录。
    $preRegisterSql=(string)$pdo->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='candidate_pre_register'")->fetchColumn();
    if($preRegisterSql!==''&&str_contains($preRegisterSql,'mobile TEXT NOT NULL UNIQUE')){
        $pdo->beginTransaction();
        try{
            $newSql=str_replace('CREATE TABLE candidate_pre_register','CREATE TABLE candidate_pre_register_rebuild',$preRegisterSql);
            $newSql=str_replace('mobile TEXT NOT NULL UNIQUE','mobile TEXT NOT NULL',$newSql);
            $columns=array_column($pdo->query('PRAGMA table_info(candidate_pre_register)')->fetchAll(),'name');$names=implode(',',array_map(fn($name)=>'"'.$name.'"',$columns));
            $pdo->exec($newSql);$pdo->exec('INSERT INTO candidate_pre_register_rebuild('.$names.') SELECT '.$names.' FROM candidate_pre_register');$pdo->exec('DROP TABLE candidate_pre_register');$pdo->exec('ALTER TABLE candidate_pre_register_rebuild RENAME TO candidate_pre_register');$pdo->commit();
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS interview_pre_register (id INTEGER PRIMARY KEY AUTOINCREMENT, candidate_id INTEGER NOT NULL, post_id INTEGER NOT NULL, answer_id INTEGER, status TEXT NOT NULL DEFAULT 'registered', created_by INTEGER, created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')), FOREIGN KEY(candidate_id) REFERENCES candidate(id), FOREIGN KEY(post_id) REFERENCES post(id), FOREIGN KEY(answer_id) REFERENCES answer(id), FOREIGN KEY(created_by) REFERENCES user(id))");
    $registrationColumns=array_column($pdo->query('PRAGMA table_info(interview_pre_register)')->fetchAll(),'name');
    if(!in_array('answer_id',$registrationColumns,true))$pdo->exec('ALTER TABLE interview_pre_register ADD COLUMN answer_id INTEGER');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_interview_pre_register_post ON interview_pre_register(post_id,status)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_interview_pre_register_candidate_status ON interview_pre_register(candidate_id,status)');
    // 将曾以“18至29岁”这类文本录入的年龄档位修正为真正的数值区间。
    $ageRules=$pdo->query("SELECT id,tier_label FROM scoring_standard WHERE dim_code='age' AND match_type='eq'")->fetchAll();
    $fixAge=$pdo->prepare("UPDATE scoring_standard SET match_type='range',match_rule=? WHERE id=?");
    foreach($ageRules as $rule){if(preg_match('/^(\d+)至(\d+)岁$/u',$rule['tier_label'],$m)){$fixAge->execute([json_encode(['min'=>(int)$m[1],'max'=>(int)$m[2]+1],JSON_UNESCAPED_UNICODE),(int)$rule['id']]);}}
    $suffixes=['group_co'=>'集团公司工作履历','listed_co'=>'上市公司工作履历','private_co'=>'非上市公司工作履历','work_years'=>'参加工作年限','prof_years'=>'从事专业年限'];$shortRules=$pdo->query("SELECT id,dim_code,tier_label FROM scoring_standard WHERE match_type='eq'")->fetchAll();$rename=$pdo->prepare('UPDATE scoring_standard SET tier_label=?,match_rule=? WHERE id=?');foreach($shortRules as $rule){$suffix=$suffixes[$rule['dim_code']]??null;if($suffix&&preg_match('/^(\d+)至(\d+)年$/u',$rule['tier_label'],$m)){$label=$m[1].'至'.$m[2].'年'.$suffix;$rename->execute([$label,json_encode(['value'=>$label],JSON_UNESCAPED_UNICODE),(int)$rule['id']]);}}
}

function seed_catalog(PDO $pdo): void {
    $dims=[['basic_info','age','年龄','35岁以下','range','{"max":35}',5],['exp_qualification','edu','学历','本科','eq','{"value":"本科"}',4],['exp_qualification','edu','学历','硕士及以上','in','{"values":["硕士","博士"]}',5],['work_history','work_years','工作年限','10年以上','range','{"min":10}',5],['skills','computer','计算机能力','熟练','eq','{"value":"熟练"}',3]];
    $st=$pdo->prepare('INSERT INTO scoring_standard(category,dim_code,dim_name,tier_label,match_type,match_rule,tier_value,version,status,sort) VALUES(?,?,?,?,?,?,?,?,?,?)');
    foreach($dims as $i=>$d)$st->execute([...$d,1,'published',$i+1]);
    $qs=[['suzhi','pinzhi','single','面对紧急任务时，您通常如何处理？','["立即梳理优先级并协调资源","等待上级给出完整指令","先处理容易完成的事项"]','立即梳理优先级并协调资源',20],['suzhi','strategy','single','跨部门意见不一致时，最有效的做法是？','["围绕共同目标明确分歧","坚持本部门方案","暂时搁置问题"]','围绕共同目标明确分歧',20]];
    $st=$pdo->prepare('INSERT INTO question_base(group_type,dim_code,q_type,stem,options,answer,score,status,sort) VALUES(?,?,?,?,?,?,?,1,?)');
    foreach($qs as $i=>$q)$st->execute([...$q,$i+1]);
}

function seed(PDO $pdo): void {
    $pdo->beginTransaction();
    try {
        $users = [
            ['admin', '系统管理员', 'admin', '13800000000'], ['hr', '张海峰', 'hr', '13800000001'],
            ['lisi', '李四', 'interviewer', '13800000002'], ['wangwu', '王五', 'interviewer', '13800000003']
        ];
        $st = $pdo->prepare('INSERT INTO user(username,password_hash,real_name,role,mobile) VALUES(?,?,?,?,?)');
        foreach ($users as $u) $st->execute([$u[0], password_hash('admin123', PASSWORD_DEFAULT), $u[1], $u[2], $u[3]]);
        $posts = [
            ['集团财务经理','集团总部','财务序列','recruiting','负责集团财务管理、预算与经营分析'],
            ['信息化项目经理','数字科技公司','技术序列','recruiting','负责集团信息化项目规划与交付'],
            ['品牌运营总监','品牌中心','管理序列','recruiting','负责品牌战略、内容和营销活动'],
            ['人力资源经理','集团总部','职能序列','reserve','负责人力资源规划与人才发展']
        ];
        $st=$pdo->prepare('INSERT INTO post(name,company,series,status,duty,q_apply_token) VALUES(?,?,?,?,?,?)');
        foreach($posts as $p) $st->execute([...$p, bin2hex(random_bytes(8))]);
        $pdo->prepare('INSERT INTO candidate_pre_register(post_id,name,mobile,status,created_by) VALUES(?,?,?,?,?)')->execute([1,'陈晓宁','13800138000','answered',2]);
        $pdo->prepare('INSERT INTO candidate(name,mobile,gender,birth_date,edu,school_tier,major,title,work_years,prof_years) VALUES(?,?,?,?,?,?,?,?,?,?)')->execute(['陈晓宁','13800138000','女','1989-06-12','本科','一本院校','会计学','中级会计师',12,10]);
        $cid=(int)$pdo->lastInsertId();
        $snap=json_encode(['name'=>'陈晓宁','mobile'=>'13800138000','edu'=>'本科'],JSON_UNESCAPED_UNICODE);
        $pdo->prepare('INSERT INTO answer(candidate_id,post_id,candidate_snapshot,idempotency_key) VALUES(?,?,?,?)')->execute([$cid,1,$snap,bin2hex(random_bytes(12))]);
        $aid=(int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO result(answer_id,eval_score,suzhi_score,postq_score,total_score) VALUES(?,?,?,?,?)')->execute([$aid,88,82,81.3,84.6]);
        $pdo->prepare('INSERT INTO interview_session(post_id,interview_date,time_range,location,qr_token,feedback_token,created_by) VALUES(?,?,?,?,?,?,?)')->execute([1,date('Y-m-d'),'14:00-16:00','第一会议室',bin2hex(random_bytes(8)),bin2hex(random_bytes(8)),2]);
        $sid=(int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO interview_candidate(session_id,candidate_id,answer_id,seq) VALUES(?,?,?,1)')->execute([$sid,$cid,$aid]);
        $pdo->prepare('INSERT INTO session_interviewer(session_id,user_id,weight,is_lead) VALUES(?,?,?,?)')->execute([$sid,3,1,1]);
        $pdo->prepare('INSERT INTO session_interviewer(session_id,user_id,weight,is_lead) VALUES(?,?,?,?)')->execute([$sid,4,1,0]);
        $pdo->commit();
    } catch(Throwable $e) { $pdo->rollBack(); throw $e; }
}

function e(?string $value): string { return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8'); }
function csrf(): string { if(empty($_SESSION['csrf'])) $_SESSION['csrf']=bin2hex(random_bytes(24)); return $_SESSION['csrf']; }
function check_csrf(): void { if(!hash_equals($_SESSION['csrf']??'', $_POST['csrf']??'')) { http_response_code(419); exit('请求已过期，请返回重试'); } }
function redirect(string $url): never {
    // Keep only validated list context when a standards mutation returns to its list.
    if (($_SERVER['REQUEST_METHOD']??'')==='POST' && ($_GET['page']??'')==='standards' && str_starts_with($url,'/index.php?')) {
        parse_str((string)parse_url($url,PHP_URL_QUERY),$query);
        if (($query['page']??'')==='standards') {
            $section=$_POST['return_section']??'';
            if (is_string($section)&&in_array($section,['conditions','suzhi'],true)) $query['section']=$section;
            $post=$_POST['return_basic_post']??'';
            if (!isset($query['basic_post'])&&is_string($post)&&($post==='unassigned'||ctype_digit($post))) $query['basic_post']=$post;
            $url='/index.php?'.http_build_query($query);
        }
    }
    header('Location: '.$url); exit;
}
function admin_user(): ?array { $u=$_SESSION['admin']??null;if($u&&($u['role']??'')==='leader'){unset($_SESSION['admin']);return null;}return $u; }
function require_admin(): void { if(!admin_user()) redirect('/index.php?page=login'); }
function can(string ...$roles): bool { $u=admin_user(); return $u&&($u['role']==='admin'||in_array($u['role'],$roles,true)); }
function flash(string $message, string $type='ok'): void { $_SESSION['flash']=[$message,$type]; }
function take_flash(): ?array { $f=$_SESSION['flash']??null; unset($_SESSION['flash']); return $f; }
function token(int $bytes=8): string { return bin2hex(random_bytes($bytes)); }
function xlsx_download(string $filename,array $headings,array $rows,string $sheet='数据'): never { $tmp=tempnam(sys_get_temp_dir(),'renzhi-xlsx-');@unlink($tmp);$path=$tmp.'.xlsx';$esc=fn($v)=>htmlspecialchars((string)$v,ENT_XML1|ENT_QUOTES,'UTF-8');$cell=fn($v)=>'<c t="inlineStr"><is><t>'.$esc($v).'</t></is></c>';$xml='<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1">'.implode('',array_map($cell,$headings)).'</row>';foreach($rows as $i=>$row)$xml.='<row r="'.($i+2).'">'.implode('',array_map($cell,$row)).'</row>';$xml.='</sheetData></worksheet>';$zip=new PharData($path,0,null,Phar::ZIP);$zip['[Content_Types].xml']='<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>';$zip['_rels/.rels']='<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>';$zip['xl/workbook.xml']='<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="'.$esc($sheet).'" sheetId="1" r:id="rId1"/></sheets></workbook>';$zip['xl/_rels/workbook.xml.rels']='<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>';$zip['xl/worksheets/sheet1.xml']=$xml;unset($zip);header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');header("Content-Disposition: attachment; filename*=UTF-8''".rawurlencode($filename.'.xlsx'));header('Content-Length: '.filesize($path));readfile($path);@unlink($path);exit; }
function xlsx_download_zip(string $filename,array $headings,array $rows,string $sheet='数据'): never { $tmp=tempnam(sys_get_temp_dir(),'renzhi-xlsx-');@unlink($tmp);$path=$tmp.'.xlsx';$esc=fn($v)=>htmlspecialchars((string)$v,ENT_XML1|ENT_QUOTES,'UTF-8');$cell=fn($v)=>'<c t="inlineStr"><is><t>'.$esc($v).'</t></is></c>';$xml='<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData><row r="1">'.implode('',array_map($cell,$headings)).'</row>';foreach($rows as $i=>$row)$xml.='<row r="'.($i+2).'">'.implode('',array_map($cell,$row)).'</row>';$xml.='</sheetData></worksheet>';$zip=new PharData($path,0,null,Phar::ZIP);$zip['[Content_Types].xml']='<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>';$zip['_rels/.rels']='<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>';$zip['xl/workbook.xml']='<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="'.$esc($sheet).'" sheetId="1" r:id="rId1"/></sheets></workbook>';$zip['xl/_rels/workbook.xml.rels']='<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>';$zip['xl/worksheets/sheet1.xml']=$xml;unset($zip);header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');header("Content-Disposition: attachment; filename*=UTF-8''".rawurlencode($filename.'.xlsx'));header('Content-Length: '.filesize($path));readfile($path);@unlink($path);exit; }
function xlsx_rows(string $path): array { if(strtolower(pathinfo($_FILES['xlsx']['name']??'',PATHINFO_EXTENSION))!=='xlsx')throw new RuntimeException('请上传 .xlsx Excel 文件');try{$zip=new PharData($path);$xml=(string)$zip['xl/worksheets/sheet1.xml']->getContent();$shared=[];if(isset($zip['xl/sharedStrings.xml'])){$strings=simplexml_load_string((string)$zip['xl/sharedStrings.xml']->getContent());foreach($strings?->xpath('//*[local-name()="si"]')?:[] as $item)$shared[]=implode('',array_map('strval',$item->xpath('.//*[local-name()="t"]')));}}catch(Throwable){throw new RuntimeException('Excel 文件无法读取，请使用系统下载的 .xlsx 模板');}$sheet=simplexml_load_string($xml);if(!$sheet)throw new RuntimeException('Excel 文件内容无效');$out=[];foreach($sheet->xpath('//*[local-name()="row"]')?:[] as $row){$cols=[];foreach($row->xpath('./*[local-name()="c"]')?:[] as $cell){$type=(string)$cell['t'];$value='';if($type==='s'){$index=(int)($cell->xpath('./*[local-name()="v"]')[0]??0);$value=$shared[$index]??'';}elseif($type==='inlineStr')$value=implode('',array_map('strval',$cell->xpath('.//*[local-name()="t"]')));else $value=(string)($cell->xpath('./*[local-name()="v"]')[0]??'');$cols[]=trim($value);}if($cols)$out[]=$cols;}if(count($out)<2)throw new RuntimeException('Excel 中没有可导入的数据，请按下载模板填写后再上传');return $out; }
function post_status(string $s): string { return ['recruiting'=>'招聘中','reserve'=>'储备中','stop'=>'已停止'][$s]??$s; }
function first_char(string $value): string { return preg_split('//u',$value,-1,PREG_SPLIT_NO_EMPTY)[0]??'?'; }
function audit(string $action,string $target='',array $detail=[]): void { db()->prepare('INSERT INTO op_log(user_id,action,target,detail,ip) VALUES(?,?,?,?,?)')->execute([admin_user()['id']??null,$action,$target,json_encode($detail,JSON_UNESCAPED_UNICODE),$_SERVER['REMOTE_ADDR']??'cli']); }
function setting(string $key,string $default=''): string { $st=db()->prepare('SELECT value FROM app_setting WHERE key=?');$st->execute([$key]);$v=$st->fetchColumn();return $v===false?$default:(string)$v; }
function rate_limit_check(string $scope,string $identity,int $max=10,int $window=300,int $block=300): bool { $pdo=db();$key=hash('sha256',$scope.'|'.$identity);$now=time();$st=$pdo->prepare('SELECT * FROM rate_limit WHERE limit_key=?');$st->execute([$key]);$r=$st->fetch();if($r&&(int)$r['blocked_until']>$now)return false;if(!$r||$now-(int)$r['window_start']>$window){$pdo->prepare('INSERT INTO rate_limit(limit_key,attempts,window_start,blocked_until) VALUES(?,1,?,0) ON CONFLICT(limit_key) DO UPDATE SET attempts=1,window_start=excluded.window_start,blocked_until=0')->execute([$key,$now]);return true;}$attempts=(int)$r['attempts']+1;$until=$attempts>$max?$now+$block:0;$pdo->prepare('UPDATE rate_limit SET attempts=?,blocked_until=? WHERE limit_key=?')->execute([$attempts,$until,$key]);return $attempts<=$max; }
function rate_limit_clear(string $scope,string $identity): void { db()->prepare('DELETE FROM rate_limit WHERE limit_key=?')->execute([hash('sha256',$scope.'|'.$identity)]); }

function ensure_interview_completion_trigger(): void {
    $pdo = db();
    $pdo->exec("CREATE TRIGGER IF NOT EXISTS interview_score_auto_complete AFTER INSERT ON interview_score BEGIN
        UPDATE interview_session SET status='done'
        WHERE id=NEW.session_id AND status IN ('pending','scoring')
          AND (SELECT COUNT(*) FROM session_interviewer WHERE session_id=NEW.session_id)>0
          AND (SELECT COUNT(*) FROM interview_candidate WHERE session_id=NEW.session_id)>0
          AND (SELECT COUNT(*) FROM interview_score WHERE session_id=NEW.session_id)>=(SELECT COUNT(*) FROM session_interviewer WHERE session_id=NEW.session_id)*(SELECT COUNT(*) FROM interview_candidate WHERE session_id=NEW.session_id);
    END");
    $pdo->exec("UPDATE interview_session SET status='done' WHERE status IN ('pending','scoring') AND (SELECT COUNT(*) FROM session_interviewer WHERE session_id=interview_session.id)>0 AND (SELECT COUNT(*) FROM interview_candidate WHERE session_id=interview_session.id)>0 AND (SELECT COUNT(*) FROM interview_score WHERE session_id=interview_session.id)>=(SELECT COUNT(*) FROM session_interviewer WHERE session_id=interview_session.id)*(SELECT COUNT(*) FROM interview_candidate WHERE session_id=interview_session.id)");
}

migrate();
ensure_interview_completion_trigger();
