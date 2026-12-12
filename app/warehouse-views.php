<?php
declare(strict_types=1);

function warehouse_hub_page(): void
{
    if (($_GET['mode']??'')==='new' || isset($_GET['edit']) || isset($_GET['remove'])) {
        records_page('warehouses');
        return;
    }
    warehouse_init();
    $pending = (int)rec_scalar('SELECT COUNT(*) FROM op_warehouse_shipments WHERE arrived_at IS NULL');
    $warehouses = rec_all('SELECT id,name,notes FROM op_warehouses ORDER BY id');
    if (in_array($_GET['saved']??null,['add','edit','delete'],true)) {
        echo '<div class="record-notice" role="status">'.h(tx('仓库列表已更新。','Warehouse list updated.')).'</div>';
    }
    ?>
    <section class="workspace-section">
      <div class="section-title"><h2><?=tx('在途订单','In-transit shipments')?></h2></div>
      <div class="workspace-grid">
        <?php workspace_card('shipments',[],tx('查看在途订单','View shipments'),'box',tx($pending.' 单待入库',"$pending pending")); ?>
        <?php workspace_card('packaging',[],tx('商品包装与头程成本','Product packaging and inbound freight'),'box'); ?>
      </div>
    </section>
    <section class="workspace-section">
      <div class="section-title">
        <h2><?=tx('海外仓库存','Warehouse inventory')?></h2>
        <a class="btn btn-primary" href="<?=h(rec_url('warehouses',['mode'=>'new']))?>"><?=icon('plus',16)?><?=tx('新增海外仓','Add warehouse')?></a>
      </div>
      <div class="workspace-grid">
        <?php foreach ($warehouses as $warehouse): $id=(int)$warehouse['id']; ?>
          <div>
            <?php workspace_card('inventory',['warehouse'=>$id],rec_warehouse_name($warehouse['name']),'warehouse',$warehouse['notes']); ?>
            <div class="row-actions form-actions">
              <?=rec_link('warehouses',tx('编辑','Edit'),['edit'=>$id])?>
              <?=rec_link('warehouses',tx('删除','Delete'),['remove'=>$id])?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
      <?php if (!$warehouses): ?>
        <div class="record-empty"><?=tx('还没有海外仓。','No warehouses yet.')?></div>
      <?php endif; ?>
    </section>
    <?php
}

function warehouse_product_names_sql(): string
{
    return 'SELECT name FROM op_warehouse_catalog UNION SELECT name FROM op_inventory UNION SELECT name FROM op_products';
}

function warehouse_inventory_page(): void
{
    $id = rec_unsigned($_GET['warehouse']??'');
    if (!$id || ($_GET['mode']??'')==='new' || isset($_GET['edit']) || isset($_GET['remove'])) {
        records_page('inventory');
        return;
    }
    warehouse_init();
    $warehouse = rec_one('SELECT name FROM op_warehouses WHERE id=?',[$id]);
    if (!$warehouse) {
        http_response_code(404);
        echo '<div class="record-empty">'.h(tx('这个海外仓已不存在。','This warehouse no longer exists.')).'</div>';
        return;
    }
    $stock = (int)rec_scalar('SELECT COALESCE(SUM(on_hand),0) FROM op_inventory WHERE warehouse_id=?',[$id]);
    $pending = (int)rec_scalar('SELECT COALESCE(SUM(l.quantity),0) FROM op_warehouse_shipments s
        JOIN op_warehouse_shipment_lines l ON l.shipment_id=s.id
        WHERE s.warehouse_id=? AND s.arrived_at IS NULL',[$id]);
    $names = warehouse_product_names_sql();
    $total = (int)rec_scalar("SELECT COUNT(*) FROM ($names)");
    $last = max(1,(int)ceil($total/25));
    $current = min($last,max(1,rec_unsigned($_GET['pg']??'')));
    $offset = ($current-1)*25;
    $rows = rec_all(<<<SQL
WITH names AS ($names)
SELECT n.name,COALESCE(iv.on_hand,0) on_hand
FROM names n
LEFT JOIN op_inventory iv ON iv.warehouse_id=? AND iv.name=n.name
ORDER BY n.name COLLATE NOCASE LIMIT 25 OFFSET $offset
SQL,[$id]);
    $scope = ['warehouse'=>$id];
    ?>
    <?php if (in_array($_GET['saved']??null,['add','edit','delete'],true)): ?>
      <div class="record-notice" role="status"><?=tx('库存记录已更新。','Inventory updated.')?></div>
    <?php endif; ?>
    <div class="record-summary">
      <div><span><?=tx('在库总数量','On hand')?></span><strong><?=h($stock)?></strong></div>
      <div><span><?=tx('在途订单数量（件）','Incoming units')?></span><strong><?=h($pending)?></strong></div>
    </div>
    <section class="record-panel">
      <div class="section-title"><h2><?=h(rec_warehouse_name($warehouse['name']))?></h2></div>
      <?php if ($rows): ?>
        <div class="record-table-wrap"><table class="record-table"><thead><tr>
        <th scope="col"><?=tx('商品','Product')?></th>
        <th scope="col"><?=tx('在库数量','On hand')?></th>
        </tr></thead><tbody>
        <?php foreach ($rows as $row): ?>
          <tr>
            <td><?=h($row['name'])?></td>
            <td><?=h($row['on_hand'])?></td>
          </tr>
        <?php endforeach; ?>
        </tbody></table></div>
      <?php else: ?>
        <div class="record-empty"><strong><?=tx('暂无商品','No products yet')?></strong><p><?=tx('创建在途订单后，商品会显示在这里。确认到仓后，数量会计入库存。','Products appear here when a shipment is created. Confirm its arrival to add the units to stock.')?></p></div>
      <?php endif; ?>
      <?php warehouse_pager('inventory',$scope,$current,$last,$total); ?>
    </section>
    <?php
}

function warehouse_pager(string $page,array $query,int $current,int $last,int $total): void
{
    ?>
    <div class="record-pager">
      <span><?=h(tx('共 '.$total.' 条记录',$total.' '.($total===1?'record':'records')))?></span>
      <?php if ($last>1): ?>
        <?php if ($current>1) echo rec_link($page,tx('上一页','Previous'),$query+['pg'=>$current-1]); ?>
        <span><?=h($current.' / '.$last)?></span>
        <?php if ($current<$last) echo rec_link($page,tx('下一页','Next'),$query+['pg'=>$current+1]); ?>
      <?php endif; ?>
    </div>
    <?php
}

function shipments_page(): void
{
    warehouse_init();
    $query = shipments_filters();
    $edit = rec_unsigned($_GET['edit']??'');
    $remove = rec_unsigned($_GET['remove']??'');
    $view = rec_unsigned($_GET['view']??'');
    $arrive = rec_unsigned($_GET['arrive']??'');
    $id = $remove ?: $edit ?: $arrive ?: $view;
    if ($id) {
        $shipment = shipments_find($id);
        if (!$shipment || (isset($query['warehouse']) && (int)$shipment['warehouse_id']!==$query['warehouse'])) {
            http_response_code(404);
            echo '<div class="record-empty">'.h(tx('这张订单已不存在。','This shipment no longer exists.')).'</div>';
            return;
        }
        if ($shipment['arrived_at']!==null) $query['status']='received';
        else unset($query['status']);
        if ($remove) shipments_confirm_delete($query,$shipment);
        elseif ($edit) shipments_form($query,$shipment);
        else shipments_detail($query,$shipment,(bool)$arrive);
    } elseif (($_GET['mode']??'')==='new') {
        shipments_form($query,[]);
    } else {
        shipments_list($query);
    }
}

function shipments_list(array $query): void
{
    $received = isset($query['status']);
    $conditions = ['s.arrived_at IS '.($received?'NOT NULL':'NULL')];
    $params = [];
    if (isset($query['warehouse'])) {
        $conditions[] = 's.warehouse_id=?';
        $params[] = $query['warehouse'];
    }
    $where = implode(' AND ',$conditions);
    $total = (int)rec_scalar("SELECT COUNT(*) FROM op_warehouse_shipments s WHERE $where",$params);
    $last = max(1,(int)ceil($total/25));
    $current = min($last,max(1,rec_unsigned($_GET['pg']??'')));
    $offset = ($current-1)*25;
    $rows = rec_all("SELECT s.*,w.name warehouse_name,
        (SELECT COUNT(*) FROM op_warehouse_shipment_lines l WHERE l.shipment_id=s.id) kinds,
        (SELECT COUNT(*) FROM op_warehouse_shipment_lines l WHERE l.shipment_id=s.id AND l.freight_cents IS NULL) unallocated,
        (SELECT SUM(quantity) FROM op_warehouse_shipment_lines l WHERE l.shipment_id=s.id) units
        FROM op_warehouse_shipments s JOIN op_warehouses w ON w.id=s.warehouse_id
        WHERE $where ORDER BY s.day DESC,s.id DESC LIMIT 25 OFFSET $offset",$params);
    $warehouseQuery = array_intersect_key($query,['warehouse'=>true]);
    ?>
    <?php if (($_GET['saved']??null)==='deleted'): ?>
      <div class="record-notice" role="status"><?=tx('订单已删除。','Shipment deleted.')?></div>
    <?php endif; ?>
    <nav class="record-tabs" aria-label="<?=tx('物流状态','Shipment status')?>">
      <?=rec_link('shipments',tx('在途','In transit'),$warehouseQuery,$received?'':'active')?>
      <?=rec_link('shipments',tx('已入库','Received'),$warehouseQuery+['status'=>'received'],$received?'active':'')?>
    </nav>
    <section class="record-panel">
      <div class="record-tools">
        <form class="record-filter" method="get">
          <input type="hidden" name="p" value="shipments">
          <?php if ($received): ?><input type="hidden" name="status" value="received"><?php endif; ?>
          <select name="warehouse" aria-label="<?=tx('筛选海外仓','Filter warehouse')?>">
            <option value=""><?=tx('全部海外仓','All warehouses')?></option>
            <?php foreach (rec_rel_options('warehouse') as $id=>$label): ?>
              <option value="<?=h($id)?>" <?= (int)($query['warehouse']??0)===(int)$id?'selected':'' ?>><?=h($label)?></option>
            <?php endforeach; ?>
          </select>
          <button class="record-button secondary" type="submit"><?=tx('查看','View')?></button>
        </form>
        <a class="btn btn-primary" href="<?=h(rec_url('shipments',$warehouseQuery+['mode'=>'new']))?>"><?=icon('plus',16)?><?=tx('新增在途订单','Add shipment')?></a>
      </div>
      <?php if ($rows): ?>
        <div class="record-table-wrap"><table class="record-table"><thead><tr>
        <th scope="col"><?=tx('发运日期','Shipment date')?></th>
        <th scope="col"><?=tx('物流公司','Carrier')?></th>
        <th scope="col"><?=tx('目的海外仓','Destination warehouse')?></th>
        <th scope="col"><?=tx('商品种数','Products')?></th>
        <th scope="col"><?=tx('总数量','Units')?></th>
        <th scope="col"><?=shipments_freight_label()?></th>
        <?php if ($received): ?><th scope="col"><?=tx('入库时间','Received at')?></th><?php endif; ?>
        <th scope="col"><?=tx('操作','Actions')?></th>
        </tr></thead><tbody>
        <?php foreach ($rows as $row): ?>
          <tr>
            <td><?=h($row['day'])?></td>
            <td><?=h($row['carrier'])?></td>
            <td><?=h(rec_warehouse_name($row['warehouse_name']))?></td>
            <td><?=h($row['kinds'])?></td>
            <td><?=h($row['units'])?></td>
            <td>
              <?=h(rec_cash((int)$row['total_cents'],'¥'))?>
              <?php if ((int)$row['kinds']>1 && (int)$row['unallocated']>0): ?>
                <span class="record-chip"><?=tx('待分摊','Pending allocation')?></span>
              <?php endif; ?>
            </td>
            <?php if ($received): ?><td><?=h($row['arrived_at'])?></td><?php endif; ?>
            <td><div class="row-actions">
              <?=rec_link('shipments',tx('查看详情','Details'),$query+['view'=>(int)$row['id']])?>
              <?php if (!$received) echo rec_link('shipments',tx('确认到仓','Confirm arrival'),$query+['arrive'=>(int)$row['id']]); ?>
              <?=rec_link('shipments',tx('编辑','Edit'),$query+['edit'=>(int)$row['id']])?>
              <?=rec_link('shipments',tx('删除','Delete'),$query+['remove'=>(int)$row['id']])?>
            </div></td>
          </tr>
        <?php endforeach; ?>
        </tbody></table></div>
      <?php else: ?>
        <div class="record-empty"><strong><?= $received?tx('暂无已入库订单','No received shipments'):tx('暂无在途订单','No in-transit shipments') ?></strong></div>
      <?php endif; ?>
      <?php warehouse_pager('shipments',$query,$current,$last,$total); ?>
    </section>
    <?php
}

function shipments_form(array $query,array $shipment): void
{
    $id = (int)($shipment['id']??0);
    $posted = isset($_POST['shipment_action']);
    $rows = $id ? shipments_lines($id) : [];
    if ($posted) {
        $savedRows = $rows;
        try { $rows = shipments_input_rows(); } catch (DomainException) { $rows = []; }
        if (!isset($_POST['product_freight'])) {
            $centsByName = [];
            foreach ($savedRows as $saved) $centsByName[strtolower($saved['name'])] = $saved['freight_cents'];
            foreach ($rows as &$row) {
                unset($row['freight_amount']);
                $row['freight_cents'] = $centsByName[strtolower(trim($row['name']))]??null;
            }
            unset($row);
        }
    }
    if (($_POST['shipment_action']??null)==='more' && count($rows)<50) $rows[]=['name'=>'','quantity'=>''];
    if (count($rows)>1 && is_string($_POST['shipment_action']??null)
        && preg_match('/^remove:([0-9]{1,2})$/D',$_POST['shipment_action'],$match)) {
        array_splice($rows,(int)$match[1],1);
    }
    if (!$rows) $rows=[['name'=>'','quantity'=>'']];
    $key = $_POST['request_key']??null;
    if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/D',$key)) $key=bin2hex(random_bytes(16));
    $warehouses = rec_rel_options('warehouse');
    $value = static fn(string $field,string $fallback): string => is_string($_POST[$field]??null) ? $_POST[$field] : $fallback;
    $selected = $value('warehouse_id',(string)($shipment['warehouse_id']??$query['warehouse']??''));
    $formQuery = $query + ($id ? ['edit'=>$id] : ['mode'=>'new']);
    $known = rec_all(warehouse_product_names_sql().' ORDER BY name LIMIT 200');
    ?>
    <section class="record-panel">
      <?php if (!$warehouses): ?>
        <h2><?=tx('请先新增海外仓','Add a warehouse first')?></h2>
        <p><?=rec_link('warehouses',tx('新增海外仓','Add warehouse'),['mode'=>'new'])?></p>
      <?php else: ?>
        <form class="record-form" data-shipment-form method="post" action="<?=h(rec_url('shipments',$formQuery))?>">
          <?=csrf_field()?>
          <?php if ($id): ?>
            <input type="hidden" name="rid" value="<?=h($id)?>">
            <input type="hidden" name="ver" value="<?=h($posted?rec_unsigned($_POST['ver']??''):(int)$shipment['ver'])?>">
          <?php else: ?>
            <input type="hidden" name="request_key" value="<?=h($key)?>">
          <?php endif; ?>
          <div class="section-title">
            <h2><?= $id ? tx('编辑订单','Edit shipment') : tx('新增在途订单','New shipment') ?></h2>
            <button type="submit" name="shipment_action" value="<?=$id?'edit':'add'?>" class="record-button"><?=tx('保存','Save')?></button>
          </div>
          <div class="field-grid">
            <label class="field"><?=tx('物流公司','Carrier')?><input name="carrier" maxlength="160" required value="<?=h($value('carrier',$shipment['carrier']??''))?>"></label>
            <label class="field"><?=tx('发运日期','Shipment date')?><input name="day" type="date" min="1900-01-01" max="2199-12-31" required value="<?=h($value('day',$shipment['day']??date('Y-m-d')))?>"></label>
            <label class="field"><?=tx('目的海外仓','Destination warehouse')?>
              <select name="warehouse_id" required>
                <option value=""><?=tx('请选择','Select a warehouse')?></option>
                <?php foreach ($warehouses as $warehouseId=>$name): ?>
                  <option value="<?=h($warehouseId)?>" <?=(string)$warehouseId===$selected?'selected':''?>><?=h($name)?></option>
                <?php endforeach; ?>
              </select>
            </label>
            <label class="field"><?=shipments_freight_label()?>
              <input name="total_cents" type="number" inputmode="decimal" min="0" max="9999999.99" step="0.01" required value="<?=h($value('total_cents',isset($shipment['total_cents'])?number_format($shipment['total_cents']/100,2,'.',''):''))?>">
            </label>
            <?php if (isset($shipment['arrived_at'])): ?>
              <label class="field"><?=tx('入库日期','Received date')?>
                <input name="received_day" type="date" min="1900-01-01" max="2199-12-31" required value="<?=h($value('received_day',substr($shipment['arrived_at'],0,10)))?>">
              </label>
            <?php endif; ?>
          </div>
          <section class="shipment-items">
            <div class="section-title"><h2><?=tx('商品明细','Products')?></h2></div>
            <p class="record-hint"><?=tx('单商品订单直接计入总运费。多商品订单可先留空，补录账单时逐项填写，合计须等于总运费。','Single-product shipments use the total freight. For mixed shipments, you can leave the allocation blank and enter each amount from the invoice later. The amounts must add up to the total freight.')?></p>
            <div data-shipment-rows>
              <?php foreach ($rows as $i=>$row) shipments_form_row($i,$row); ?>
            </div>
            <template data-shipment-template><?php shipments_form_row(0,['name'=>'','quantity'=>'']); ?></template>
            <datalist id="warehouse-known-products"><?php foreach ($known as $item): ?><option value="<?=h($item['name'])?>"></option><?php endforeach; ?></datalist>
            <div class="row-actions">
              <button type="submit" name="shipment_action" value="more" formnovalidate data-shipment-add class="record-button secondary"><?=tx('＋ 新增商品行','+ Add product')?></button>
              <?=rec_link('shipments',tx('返回列表','Back to list'),$query,'record-button secondary')?>
            </div>
          </section>
        </form>
      <?php endif; ?>
    </section>
    <?php
}

function shipments_form_row(int $index,array $row): void
{
    $freight = $row['freight_amount']??(isset($row['freight_cents']) ? number_format($row['freight_cents']/100,2,'.','') : '');
    ?>
    <div class="shipment-row" data-shipment-row>
      <label class="field"><?=tx('商品','Product')?><input name="product[]" list="warehouse-known-products" maxlength="160" value="<?=h($row['name'])?>"></label>
      <label class="field"><?=tx('数量','Quantity')?><input name="quantity[]" type="number" inputmode="numeric" min="1" max="9999999" step="1" value="<?=h($row['quantity'])?>"></label>
      <label class="field"><?=shipments_split_label()?><input name="product_freight[]" type="number" inputmode="decimal" min="0" max="9999999.99" step="0.01" value="<?=h($freight)?>"></label>
      <button type="submit" name="shipment_action" value="remove:<?=h($index)?>" formnovalidate data-shipment-remove class="record-button secondary"><?=tx('移除','Remove')?></button>
    </div>
    <?php
}

function shipments_detail(array $query,array $shipment,bool $confirm): void
{
    $id = (int)$shipment['id'];
    $received = $shipment['arrived_at']!==null;
    $items = shipments_lines($id);
    $single = count($items)===1;
    ?>
    <?php if (($_GET['saved']??null)==='arrived'): ?>
      <div class="record-notice" role="status"><?=tx('已确认到仓，商品库存已更新。','Arrival confirmed. Inventory updated.')?></div>
    <?php elseif (($_GET['saved']??null)==='record'): ?>
      <div class="record-notice" role="status"><?=tx('订单已保存。','Shipment saved.')?></div>
    <?php endif; ?>
    <section class="record-panel">
      <div class="section-title">
        <h2><?= $confirm && !$received ? tx('确认到仓','Confirm arrival') : tx('订单详情','Shipment details') ?></h2>
        <span class="record-chip <?=$received?'done':''?>"><?= $received?tx('已入库','Received'):tx('在途','In transit') ?></span>
      </div>
      <div class="record-summary">
        <div><span><?=tx('物流公司','Carrier')?></span><strong><?=h($shipment['carrier'])?></strong></div>
        <div><span><?=tx('目的海外仓','Destination warehouse')?></span>
          <?=rec_link('inventory',rec_warehouse_name($shipment['warehouse_name']),['warehouse'=>(int)$shipment['warehouse_id']])?>
        </div>
        <div><span><?=shipments_freight_label()?></span><strong><?=h(rec_cash((int)$shipment['total_cents'],'¥'))?></strong></div>
      </div>
      <p><?=tx('发运日期','Shipment date')?> <?=h($shipment['day'])?>
        <?php if ($received): ?> · <?=tx('入库时间','Received at')?> <?=h($shipment['arrived_at'])?><?php endif; ?>
      </p>
      <div class="record-table-wrap"><table class="record-table">
        <thead><tr><th scope="col"><?=tx('商品','Product')?></th><th scope="col"><?=tx('数量','Quantity')?></th><th scope="col"><?=shipments_split_label()?></th></tr></thead>
        <tbody><?php foreach ($items as $item): $freight = $single ? $shipment['total_cents'] : $item['freight_cents']; ?>
          <tr><td><?=h($item['name'])?></td><td><?=h($item['quantity'])?></td><td><?=h($freight===null ? tx('待分摊','Pending allocation') : rec_cash((int)$freight,'¥'))?></td></tr>
        <?php endforeach; ?></tbody>
      </table></div>
      <div class="row-actions form-actions">
        <?php if ($confirm && !$received): ?>
          <form class="record-form" method="post" action="<?=h(rec_url('shipments',$query+['arrive'=>$id]))?>">
            <?=csrf_field()?><input type="hidden" name="rid" value="<?=h($id)?>"><input type="hidden" name="ver" value="<?=h($shipment['ver'])?>">
            <label class="field"><?=tx('入库日期','Received date')?>
              <input name="received_day" type="date" min="1900-01-01" max="2199-12-31" required value="<?=h(is_string($_POST['received_day']??null)?$_POST['received_day']:date('Y-m-d'))?>">
            </label>
            <div class="row-actions">
              <button type="submit" name="shipment_action" value="arrive" class="record-button"><?=tx('确认并入库','Receive into stock')?></button>
              <?=rec_link('shipments',tx('取消','Cancel'),$query+['view'=>$id],'record-button secondary')?>
            </div>
          </form>
        <?php else: ?>
          <?php if (!$received): ?>
            <?=rec_link('shipments',tx('确认到仓','Confirm arrival'),$query+['arrive'=>$id],'record-button')?>
          <?php endif; ?>
          <?=rec_link('shipments',tx('编辑订单','Edit shipment'),$query+['edit'=>$id],'record-button secondary')?>
          <?=rec_link('shipments',tx('删除订单','Delete shipment'),$query+['remove'=>$id],'record-button secondary')?>
          <?=rec_link('shipments',tx('返回列表','Back to list'),$query,'record-button secondary')?>
        <?php endif; ?>
      </div>
    </section>
    <?php
}

function shipments_confirm_delete(array $query,array $shipment): void
{
    $id = (int)$shipment['id'];
    ?>
    <section class="record-panel">
      <h2><?=tx('删除订单','Delete shipment')?></h2>
      <p><?=h($shipment['day'].' · '.$shipment['carrier'].' · '.rec_warehouse_name($shipment['warehouse_name']))?></p>
      <?php if ($shipment['arrived_at']!==null): ?>
        <p><?=tx('删除已入库订单会从库存扣除该订单的商品数量。','Deleting this receipt subtracts its units from inventory.')?></p>
      <?php endif; ?>
      <form class="row-actions form-actions" method="post" action="<?=h(rec_url('shipments',$query+['remove'=>$id]))?>">
        <?=csrf_field()?><input type="hidden" name="rid" value="<?=h($id)?>"><input type="hidden" name="ver" value="<?=h($shipment['ver'])?>">
        <button type="submit" name="shipment_action" value="delete" class="record-button danger"><?=tx('确认删除','Confirm deletion')?></button>
        <?=rec_link('shipments',tx('取消','Cancel'),$query,'record-button secondary')?>
      </form>
    </section>
    <?php
}
