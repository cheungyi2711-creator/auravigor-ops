<?php
declare(strict_types=1);

function packaging_page(): void
{
    $name = $_GET['product'] ?? '';
    if ($name === '') {
        packaging_list();
        return;
    }
    $profile = is_string($name) ? packaging_product($name) : null;
    if (!$profile) {
        http_response_code(404);
        echo '<div class="record-empty">'.h(tx('无法找到这个商品。','This product could not be found.')).'</div>';
        return;
    }
    if (($_GET['mode'] ?? '') === 'edit') {
        packaging_form($profile);
        return;
    }
    $freight = warehouse_product_freight();
    packaging_detail($profile,$freight[$profile['name']] ?? []);
}

function packaging_list(): void
{
    $products = packaging_products();
    $freight = warehouse_product_freight();
    ?>
    <section class="record-panel">
      <div class="section-title">
        <h2><?=tx('商品包装清单','Product cartons')?></h2>
        <?=rec_link('shipments',tx('查看运单','View shipments'))?>
      </div>
      <?php if ($products): ?>
        <div class="record-table-wrap"><table class="record-table">
          <thead><tr>
            <th scope="col"><?=tx('商品','Product')?></th>
            <th scope="col"><?=tx('大箱外尺寸（长 × 宽 × 高）','Large carton (L × W × H)')?></th>
            <th scope="col"><?=tx('小箱外尺寸（长 × 宽 × 高）','Small carton (L × W × H)')?></th>
            <th scope="col"><?=tx('头程均价（RMB / 件）','Avg. first-mile freight (RMB / unit)')?></th>
            <th scope="col"><?=tx('操作','Actions')?></th>
          </tr></thead>
          <tbody>
          <?php foreach ($products as $profile):
              $product = ['product'=>$profile['name']];
              $cost = $freight[$profile['name']] ?? [];
              $pending = $cost['pending_shipments'] ?? 0;
              ?>
            <tr>
              <td><?=rec_link('packaging',$profile['name'],$product)?></td>
              <?php foreach (['large','small'] as $carton): $weight = packaging_weight($profile,$carton); ?>
                <td>
                  <?=h(packaging_dimensions($profile,$carton))?>
                  <?php if ($weight['mode'] !== null): ?>
                    <p class="muted"><small><?=h(packaging_weight_mode($weight['mode']).' · '.packaging_display_weight($weight['chargeable_kg']))?></small></p>
                  <?php endif; ?>
                </td>
              <?php endforeach; ?>
              <td>
                <?=h(packaging_freight_price($profile,$cost))?>
                <?php if (isset($profile['manual_freight_cents'])): ?>
                  <p class="muted"><small><?=tx('手动填写','Manual entry')?></small></p>
                <?php endif; ?>
                <?php if ($pending): ?>
                  <p class="muted"><small><?=h(tx($pending.' 票待分摊',$pending.($pending === 1 ? ' shipment to allocate' : ' shipments to allocate')))?></small></p>
                <?php endif; ?>
              </td>
              <td><?=rec_link('packaging',packaging_edit_label($profile),$product+['mode'=>'edit'])?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table></div>
      <?php else: ?>
        <div class="record-empty"><?=tx('暂无商品。','No products yet.')?></div>
      <?php endif; ?>
    </section>
    <?php
}

function packaging_detail(array $profile,array $freight): void
{
    $product = ['product'=>$profile['name']];
    $large = packaging_weight($profile,'large');
    $small = packaging_weight($profile,'small');
    $pending = $freight['pending_shipments'] ?? 0;
    $includedUnits = $freight['shipped_units'] ?? 0;
    ?>
    <?php if (($_GET['saved'] ?? '') === 'record'): ?>
      <div class="record-notice" role="status"><?=tx('包装资料已保存。','Carton details saved.')?></div>
    <?php endif; ?>
    <section class="record-panel">
      <div class="section-title">
        <h2><?=h($profile['name'])?></h2>
        <?=rec_link('packaging',packaging_edit_label($profile),$product+['mode'=>'edit'],'record-button secondary')?>
      </div>
      <div class="record-table-wrap"><table class="record-table">
        <thead><tr>
          <th scope="col"><?=tx('纸箱','Carton')?></th>
          <th scope="col"><?=tx('外尺寸（长 × 宽 × 高）','Outer dimensions (L × W × H)')?></th>
          <th scope="col"><?=tx('每箱装量','Packed quantity')?></th>
          <th scope="col"><?=tx('实重','Actual weight')?></th>
          <th scope="col"><?=tx('体积重','Volumetric weight')?></th>
          <th scope="col"><?=tx('计费重','Chargeable weight')?></th>
          <th scope="col"><?=tx('计费方式','Billing basis')?></th>
        </tr></thead>
        <tbody>
          <?php packaging_carton_row($profile,'large',$large); ?>
          <?php packaging_carton_row($profile,'small',$small); ?>
        </tbody>
      </table></div>
      <?php if (isset($profile['volume_divisor'])): ?>
        <p class="record-hint"><?=tx('物流商体积系数','Carrier volumetric divisor')?> <?=h(number_format((int)$profile['volume_divisor']))?> cm³/kg</p>
      <?php endif; ?>
      <?php if ($large['mode'] === null || $small['mode'] === null): ?>
        <p class="record-hint"><?=tx('填写纸箱外尺寸、装箱毛重和物流商的体积系数后可计算计费重。','Enter the carton dimensions, packed gross weight and carrier divisor to calculate its chargeable weight.')?></p>
      <?php endif; ?>
    </section>
    <section class="record-panel">
      <div class="section-title">
        <h2><?=tx('头程物流成本','First-mile freight')?></h2>
        <?=rec_link('shipments',tx('查看运单','View shipments'))?>
      </div>
      <div class="record-summary">
        <div>
          <span><?=tx('头程均价（RMB / 件）','Avg. first-mile freight (RMB / unit)')?></span>
          <strong><?=h(packaging_freight_price($profile,$freight))?></strong>
          <?php if (isset($profile['manual_freight_cents'])): ?>
            <span><?=tx('手动填写','Manual entry')?></span>
          <?php elseif ($includedUnits > 0): ?>
            <span><?=tx('按运单计算','Calculated from shipments')?></span>
          <?php endif; ?>
        </div>
        <?php if (isset($profile['manual_freight_cents']) && $includedUnits > 0): ?>
          <div><span><?=tx('运单均价参考（RMB / 件）','Shipment reference (RMB / unit)')?></span><strong><?=h(packaging_invoice_price($freight))?></strong></div>
        <?php endif; ?>
        <?php if ($includedUnits > 0): ?>
          <div><span><?=tx('运单计入件数','Units included from shipments')?></span><strong><?=h(number_format($includedUnits))?></strong></div>
        <?php endif; ?>
      </div>
      <?php if ($pending): ?>
        <p class="record-hint"><?=h(tx($pending.' 票混装运单待填写账单分摊。',$pending.' mixed-product '.($pending===1?'shipment needs':'shipments need').' invoice allocations.'))?></p>
      <?php endif; ?>
      <?=rec_link('packaging',tx('返回商品清单','Back to product list'),[],'record-button secondary')?>
    </section>
    <?php
}

function packaging_carton_row(array $profile,string $carton,array $weight): void
{
    $large = $carton === 'large';
    $quantity = $profile[$large?'large_small_cartons':'small_units'] ?? null;
    ?>
    <tr>
      <td><?= $large ? tx('大纸箱','Large carton') : tx('小纸箱','Small carton') ?></td>
      <td><?=h(packaging_dimensions($profile,$carton))?></td>
      <td><?=h($quantity===null ? '—' : $quantity.($large ? tx(' 小箱',' small cartons') : tx(' 件',' units')))?></td>
      <td><?=h(packaging_display_weight($weight['actual_kg']))?></td>
      <td><?=h(packaging_display_weight($weight['volumetric_kg']))?></td>
      <td><?=h(packaging_display_weight($weight['chargeable_kg']))?></td>
      <td><?=h(packaging_weight_mode($weight['mode']))?></td>
    </tr>
    <?php
}

function packaging_form(array $profile): void
{
    $product = ['product'=>$profile['name']];
    $posted = ($_POST['action'] ?? null) === 'save';
    $value = static fn(string $field): mixed => $posted && is_string($_POST[$field] ?? null)
        ? $_POST[$field] : ($profile[$field] ?? '');
    $manual = $posted && is_string($_POST['manual_freight_cents'] ?? null)
        ? $_POST['manual_freight_cents']
        : (isset($profile['manual_freight_cents']) ? number_format($profile['manual_freight_cents']/100,2,'.','') : '');
    $fields = [
        'length_cm'=>[tx('外长（cm）','Outer length (cm)'),'0.001'],
        'width_cm'=>[tx('外宽（cm）','Outer width (cm)'),'0.001'],
        'height_cm'=>[tx('外高（cm）','Outer height (cm)'),'0.001'],
        'gross_kg'=>[tx('装箱毛重（kg）','Packed gross weight (kg)'),'0.001'],
    ];
    ?>
    <form class="record-form" method="post" action="<?=h(rec_url('packaging',$product+['mode'=>'edit']))?>">
      <?=csrf_field()?>
      <input type="hidden" name="action" value="save">
      <input type="hidden" name="product" value="<?=h($profile['name'])?>">
      <input type="hidden" name="ver" value="<?=h($value('ver') ?: 0)?>">
      <div class="section-title"><h2><?=h($profile['name'])?></h2></div>
      <?php foreach (['large'=>tx('大纸箱','Large carton'),'small'=>tx('小纸箱','Small carton')] as $carton=>$heading): ?>
        <section class="record-panel">
          <h2><?=h($heading)?></h2>
          <div class="field-grid">
            <?php foreach ($fields as $suffix=>[$label,$step]):
                $field = $carton.'_'.$suffix;
                packaging_number_field($field,$label,$step,$value($field));
            endforeach;
            if ($carton==='large') {
                packaging_number_field('large_small_cartons',tx('每大箱装多少小箱','Small cartons per large carton'),'1',$value('large_small_cartons'));
                packaging_number_field('volume_divisor',tx('物流商体积系数，两种纸箱共用（cm³/kg）','Carrier divisor for both cartons (cm³/kg)'),'1',$value('volume_divisor'));
            } else {
                packaging_number_field('small_units',tx('每小箱装多少件','Units per small carton'),'1',$value('small_units'));
            } ?>
          </div>
        </section>
      <?php endforeach; ?>
      <section class="record-panel">
        <h2><?=tx('头程物流均价','Average first-mile freight')?></h2>
        <p class="muted"><?=tx('可直接填写每件商品的头程运费。留空时按已录入运费的运单计算。','Enter the first-mile freight per unit. Leave it blank to calculate the average from shipments with recorded freight.')?></p>
        <div class="field-grid">
          <?php packaging_number_field('manual_freight_cents',tx('每件头程均价（RMB）','Average first-mile freight per unit (RMB)'),'0.01',$manual); ?>
        </div>
      </section>
      <div class="row-actions">
        <button type="submit" class="record-button"><?=tx('保存','Save')?></button>
        <?=rec_link('packaging',tx('取消','Cancel'),$product,'record-button secondary')?>
      </div>
    </form>
    <?php
}

function packaging_number_field(string $name,string $label,string $step,mixed $value): void
{
    $min = $step === '0.01' ? '0' : $step;
    $max = match($step) {
        '1'=>'9999999',
        '0.01'=>'9999999.99',
        default=>'9999999.999',
    };
    ?>
    <label class="field">
      <?=h($label)?>
      <input name="<?=h($name)?>" type="number" min="<?=h($min)?>" max="<?=h($max)?>" step="<?=h($step)?>" inputmode="<?=$step==='1'?'numeric':'decimal'?>" value="<?=h($value)?>">
    </label>
    <?php
}

function packaging_edit_label(array $profile): string
{
    return empty($profile['ver']) ? tx('填写包装','Add carton details') : tx('编辑包装','Edit carton details');
}

function packaging_display_number(float $value): string
{
    return rtrim(rtrim(number_format($value,3,'.',''),'0'),'.');
}

function packaging_dimensions(array $profile,string $carton): string
{
    $dimensions = [];
    foreach (['length','width','height'] as $axis) {
        $value = $profile[$carton.'_'.$axis.'_cm'] ?? null;
        $dimensions[] = $value === null ? '—' : packaging_display_number((float)$value);
    }
    return $dimensions === ['—','—','—'] ? '—' : implode(' × ',$dimensions).' cm';
}

function packaging_display_weight(?float $weight): string
{
    if ($weight === null) {
        return '—';
    }
    return $weight > 0 && $weight < 0.001 ? '< 0.001 kg' : packaging_display_number($weight).' kg';
}

function packaging_weight_mode(?string $mode): string
{
    return match($mode) {
        'actual'=>tx('按实重','Actual weight'),
        'volumetric'=>tx('按体积重','Volumetric weight'),
        'equal'=>tx('两者相等','Both equal'),
        default=>'—',
    };
}

function packaging_freight_price(array $profile,array $freight): string
{
    return isset($profile['manual_freight_cents'])
        ? rec_cash($profile['manual_freight_cents'],'¥')
        : packaging_invoice_price($freight);
}

function packaging_invoice_price(array $freight): string
{
    $units = $freight['shipped_units'] ?? 0;
    return $units > 0 ? rec_cash((int)round($freight['freight_cents']/$units),'¥') : '—';
}
