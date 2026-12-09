<?php
function render_professional_preview(array $questions, bool $basic=false): void {
    if($basic)$questions=self_assessment_questions($questions);
    ?><link rel="stylesheet" href="/assets/professional-preview.css?v=<?=asset_mtime('professional-preview.css')?>"><script src="/assets/professional-preview.js?v=<?=asset_mtime('professional-preview.js')?>" defer></script>
    <?php foreach($questions as $q):?>
    <template id="professional-preview-<?=(int)$q['id']?>" data-post="<?=e($q['post_name'])?>" data-type="<?=e(question_type_label($q['q_type']))?>" data-score="<?=e((string)$q['score'])?>">
      <fieldset class="h5-question self-rating-question"><legend><span class="self-rating-scope"><?=$basic?'基本素质':'专业技能'?></span><?=e($q['stem'])?> <small>（<?=e(question_type_label($q['q_type']))?>）</small></legend>
      <?php if($q['q_type']==='rating'):render_self_assessment_stars($q+['scope'=>'preview']);else:?><div class="self-rating-options <?=e(assessment_choice_layout((string)($q['options']??'[]')))?>">
      <?php if($q['q_type']==='short'):?><textarea rows="4" aria-label="回答" placeholder="请填写您的回答"></textarea>
      <?php else:foreach(json_decode($q['options']??'[]',true)?:[] as $option):?><label><input type="<?=$q['q_type']==='multi'?'checkbox':'radio'?>" name="professional_preview_choice" value="<?=e((string)$option)?>"><span><?=e((string)$option)?></span></label><?php endforeach;endif;?></div><?php endif;?></fieldset>
    </template><?php endforeach;?>
    <dialog id="professional-preview-dialog" class="professional-preview-dialog" aria-labelledby="professional-preview-title">
      <header><div><small>应聘者作答视角</small><h2 id="professional-preview-title"><?=$basic?'基本素质题预览':'岗位专业题预览'?></h2></div><button type="button" data-professional-preview-close class="professional-preview-close" aria-label="关闭预览">×</button></header>
      <div class="professional-preview-body"><div class="professional-preview-meta"><b data-preview-post></b><div><span data-preview-type></span><span data-preview-score></span></div><p>可试选体验，关闭后清空，不保存作答结果。</p></div>
      <iframe class="professional-preview-frame" title="手机端题目预览" sandbox="allow-same-origin" data-professional-preview-content></iframe></div>
      <footer><span>当前仅预览此题</span><button type="button" class="btn primary" data-professional-preview-close>关闭预览</button></footer>
    </dialog><?php
}
