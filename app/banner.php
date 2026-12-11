<?php
declare(strict_types=1);

function golden_gate_banner(): void
{
    ?>
    <figure class="golden-gate-banner">
      <img class="golden-gate-photo" src="?p=banner" width="1680" height="611"
           alt="<?=tx('两人并肩站在落日中的金门大桥上，手持 AuraVigor 产品。','Two people stand together on the Golden Gate Bridge at sunset with AuraVigor products.')?>">
      <figcaption class="golden-gate-caption">
        <p class="golden-gate-zh" lang="zh-CN">我们基佬就爱喝<span class="golden-gate-wordmark">EAA</span></p>
        <p class="golden-gate-nl" lang="nl">Wij homo’s drinken dolgraag EAA.</p>
      </figcaption>
    </figure>
    <?php
}
