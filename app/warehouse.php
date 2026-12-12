<?php
declare(strict_types=1);

function warehouse_init(): void
{
    static $ready = false;
    if ($ready) return;
    records_init();
    $freightColumn = "SELECT 1 FROM pragma_table_info('op_warehouse_shipment_lines') WHERE name='freight_cents'";
    if (!rec_scalar($freightColumn)) {
        $db = db();
        $db->exec('BEGIN IMMEDIATE');
        try {
            $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS op_warehouse_catalog (
    id INTEGER PRIMARY KEY,
    name TEXT NOT NULL UNIQUE COLLATE NOCASE
);
CREATE TABLE IF NOT EXISTS op_warehouse_shipments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    request_key TEXT NOT NULL UNIQUE,
    warehouse_id INTEGER NOT NULL REFERENCES op_warehouses(id),
    carrier TEXT NOT NULL,
    day TEXT NOT NULL,
    total_cents INTEGER NOT NULL CHECK (total_cents >= 0),
    arrived_at TEXT,
    ver INTEGER NOT NULL DEFAULT 1
);
CREATE INDEX IF NOT EXISTS op_shipment_warehouse_status
    ON op_warehouse_shipments(warehouse_id,arrived_at,day DESC);
CREATE INDEX IF NOT EXISTS op_shipment_pending
    ON op_warehouse_shipments(day DESC,id DESC) WHERE arrived_at IS NULL;
CREATE TABLE IF NOT EXISTS op_warehouse_shipment_lines (
    shipment_id INTEGER NOT NULL REFERENCES op_warehouse_shipments(id) ON DELETE CASCADE,
    product_id INTEGER NOT NULL REFERENCES op_warehouse_catalog(id),
    quantity INTEGER NOT NULL CHECK (quantity > 0),
    freight_cents INTEGER CHECK (freight_cents IS NULL OR (typeof(freight_cents)='integer' AND freight_cents >= 0)),
    PRIMARY KEY (shipment_id, product_id)
) WITHOUT ROWID;
SQL);
            if (!rec_scalar($freightColumn)) {
                $db->exec("ALTER TABLE op_warehouse_shipment_lines ADD COLUMN freight_cents INTEGER
                    CHECK (freight_cents IS NULL OR (typeof(freight_cents)='integer' AND freight_cents >= 0))");
            }
            $db->exec('COMMIT');
        } catch (Throwable $error) {
            $db->exec('ROLLBACK');
            throw $error;
        }
    }
    $ready = true;
}

function shipments_find(int $id): array
{
    return rec_one('SELECT s.*,w.name AS warehouse_name FROM op_warehouse_shipments s
        JOIN op_warehouses w ON w.id=s.warehouse_id WHERE s.id=?', [$id]);
}

function shipments_lines(int $id): array
{
    return rec_all('SELECT p.name,l.quantity,l.freight_cents FROM op_warehouse_shipment_lines l
        JOIN op_warehouse_catalog p ON p.id=l.product_id WHERE l.shipment_id=? ORDER BY p.name', [$id]);
}

function warehouse_product_freight(): array
{
    warehouse_init();
    $rows = rec_all(<<<'SQL'
WITH splits AS (
    SELECT shipment_id,COUNT(*) products,COUNT(freight_cents) allocated,SUM(freight_cents) split_cents
    FROM op_warehouse_shipment_lines GROUP BY shipment_id
), amounts AS (
    SELECT l.product_id,l.quantity,
        CASE WHEN x.products=1 THEN s.total_cents
             WHEN x.allocated=x.products AND x.split_cents=s.total_cents THEN l.freight_cents
        END freight_cents
    FROM op_warehouse_shipment_lines l
    JOIN op_warehouse_shipments s ON s.id=l.shipment_id
    JOIN splits x ON x.shipment_id=l.shipment_id
)
SELECT p.name,COALESCE(SUM(a.freight_cents),0) freight_cents,
    SUM(CASE WHEN a.freight_cents IS NOT NULL THEN a.quantity ELSE 0 END) shipped_units,
    COUNT(a.freight_cents) included_shipments,COUNT(*)-COUNT(a.freight_cents) pending_shipments
FROM amounts a JOIN op_warehouse_catalog p ON p.id=a.product_id GROUP BY p.id
SQL);
    return array_column($rows,null,'name');
}

function shipments_filters(): array
{
    $warehouse = rec_unsigned($_GET['warehouse']??'');
    $query = $warehouse ? ['warehouse'=>$warehouse] : [];
    if (($_GET['status']??'')==='received') $query['status']='received';
    return $query;
}

function shipments_input_rows(): array
{
    $names = $_POST['product']??[];
    $quantities = $_POST['quantity']??[];
    if (!is_array($names) || !is_array($quantities) || !array_is_list($names) || !array_is_list($quantities)
        || count($names)!==count($quantities) || count($names)>50) {
        throw new DomainException(tx('商品行无效，每个订单最多可录入 50 种商品。','Invalid product rows. A shipment can contain up to 50 products.'));
    }
    $freight = $_POST['product_freight']??array_fill(0,count($names),'');
    if (!is_array($freight) || !array_is_list($freight) || count($freight)!==count($names)) {
        throw new DomainException(tx('运费分摊明细无效。','Invalid freight allocation rows.'));
    }
    $rows = [];
    foreach ($names as $index=>$name) {
        if (!is_string($name) || !is_string($quantities[$index]) || !is_string($freight[$index])) {
            throw new DomainException(tx('商品行无效。','Invalid product rows.'));
        }
        $rows[] = ['name'=>$name,'quantity'=>$quantities[$index],'freight_amount'=>$freight[$index]];
    }
    return $rows;
}

function shipments_post_field(string $key, string $type, string $label): mixed
{
    return rec_parse_field(['label'=>$label, 'type'=>$type, 'required'=>true], $_POST[$key]??'');
}

function shipments_freight_label(): string
{
    return tx('运费总金额（RMB）','Total shipping cost (RMB)');
}

function shipments_split_label(): string
{
    return tx('分摊运费（RMB）','Allocated freight (RMB)');
}

function shipments_validated_items(): array
{
    $nameField = ['label'=>tx('商品','Product'), 'type'=>'text', 'required'=>true];
    $quantityField = ['label'=>tx('数量','Quantity'), 'type'=>'positive', 'required'=>true];
    $freightField = ['label'=>shipments_split_label(),'type'=>'money','required'=>false];
    $items = [];
    foreach (shipments_input_rows() as $row) {
        if (trim($row['name'])==='' && trim($row['quantity'])==='' && trim($row['freight_amount'])==='') continue;
        $name = rec_parse_field($nameField, $row['name']);
        $quantity = rec_parse_field($quantityField, $row['quantity']);
        $key = strtolower($name);
        if (isset($items[$key])) {
            throw new DomainException(tx('同一商品请填写在一行里。','Enter each product on one line.'));
        }
        $items[$key] = ['name'=>$name,'quantity'=>$quantity,'freight_cents'=>rec_parse_field($freightField,$row['freight_amount'])];
    }
    if (!$items) throw new DomainException(tx('请至少填写一种商品及其数量。','Enter at least one product and its quantity.'));
    return $items;
}

function shipments_allocated_items(array $items,int $total,array $previousItems=[]): array
{
    if (count($items)===1) {
        $key = array_key_first($items);
        $entered = $items[$key]['freight_cents'];
        if ($entered!==null && $entered!==$total) {
            throw new DomainException(tx('单商品订单使用总运费，请清空分摊运费或填入总运费。','Single-product shipments use the total freight. Clear the allocation or enter the full amount.'));
        }
        $items[$key]['freight_cents'] = null;
        return $items;
    }
    foreach ($previousItems as $item) {
        $key = strtolower($item['name']);
        if (isset($items[$key])) $items[$key]['freight_cents'] = $item['freight_cents'];
    }
    $amounts = array_filter(array_column($items,'freight_cents'),static fn($amount): bool => $amount!==null);
    if ($amounts && count($amounts)!==count($items)) {
        throw new DomainException(tx('请填写每个商品的分摊运费，无运费的商品填 0。','Enter allocated freight for every product. Use 0 when a product has no charge.'));
    }
    if ($amounts && array_sum($amounts)!==$total) {
        throw new DomainException(tx('各商品分摊运费之和必须等于运费总金额。','Allocated freight must add up to the total shipping cost.'));
    }
    return $items;
}

function shipments_redirect(int $id, string $notice, array $filters, bool $received=false): never
{
    $query = ['saved'=>$notice]+$filters;
    if ($id) $query['view']=$id;
    if ($received) $query['status']='received';
    else unset($query['status']);
    header('Location: '.rec_url('shipments',$query), true,303);
    exit;
}

function shipments_post(): void
{
    warehouse_init();
    $action = $_POST['shipment_action']??'';
    if (!is_string($action)) throw new DomainException(tx('操作无效。','Invalid action.'));
    if ($action==='more' || preg_match('/^remove:[0-9]{1,2}$/D',$action)) {
        shipments_input_rows();
        return;
    }
    if (!in_array($action,['add','edit','arrive','delete'],true)) {
        throw new DomainException(tx('操作无效。','Invalid action.'));
    }
    $id = rec_unsigned($_POST['rid']??'');
    $ver = rec_unsigned($_POST['ver']??'');
    $key = '';
    if ($action==='add' || $action==='edit') {
        $warehouse = shipments_post_field('warehouse_id','warehouse',tx('目的海外仓','Destination warehouse'));
        $carrier = shipments_post_field('carrier','text',tx('物流公司','Carrier'));
        $day = shipments_post_field('day','date',tx('发运日期','Shipment date'));
        $total = shipments_post_field('total_cents','money',shipments_freight_label());
        $items = shipments_validated_items();
    }
    if ($action==='add') {
        $key = $_POST['request_key']??'';
        if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/D',$key)) {
            throw new DomainException(tx('表单已失效，请重新打开新增页面。','This form has expired. Reopen the new shipment page.'));
        }
    }

    $db = db();
    $filter = shipments_filters();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $shipment = $action==='add' ? [] : shipments_find($id);
        if ($action!=='add' && (!$shipment || (isset($filter['warehouse']) && (int)$shipment['warehouse_id']!==$filter['warehouse']))) {
            throw new DomainException(shipments_changed());
        }
        $received = ($shipment['arrived_at']??null)!==null;
        if ($action!=='add' && !($action==='arrive' && $received) && (int)$shipment['ver']!==$ver) {
            throw new DomainException(shipments_changed());
        }
        if ($action==='arrive') {
            if (!$received) {
                $receipt = isset($_POST['received_day'])
                    ? shipments_post_field('received_day','date',tx('入库日期','Received date')) : date('Y-m-d');
                shipments_receive($db,$shipment,$receipt);
            }
        } elseif ($action==='delete') {
            if ($received) shipments_reconcile_inventory($db,[],[],$shipment,shipments_lines($id));
            $db->prepare('DELETE FROM op_warehouse_shipments WHERE id=?')->execute([$id]);
        } elseif ($action==='add') {
            $existing = rec_one('SELECT id,warehouse_id,arrived_at FROM op_warehouse_shipments WHERE request_key=?',[$key]);
            if ($existing) {
                $db->exec('COMMIT');
                if (isset($filter['warehouse'])) $filter['warehouse']=(int)$existing['warehouse_id'];
                shipments_redirect((int)$existing['id'],'record',$filter,$existing['arrived_at']!==null);
            }
            $db->prepare('INSERT INTO op_warehouse_shipments(request_key,warehouse_id,carrier,day,total_cents)
                VALUES(?,?,?,?,?)')->execute([$key,$warehouse,$carrier,$day,$total]);
            $id = (int)$db->lastInsertId();
            shipments_save_items($db,$id,shipments_allocated_items($items,$total));
            if (isset($filter['warehouse'])) $filter['warehouse']=$warehouse;
        } else {
            $splitOmitted = !isset($_POST['product_freight']);
            $beforeItems = $received || $splitOmitted ? shipments_lines($id) : [];
            $items = shipments_allocated_items($items,$total,$splitOmitted ? $beforeItems : []);
            $receivedAt = $shipment['arrived_at'];
            if ($received && isset($_POST['received_day'])) {
                $receipt = shipments_post_field('received_day','date',tx('入库日期','Received date'));
                if ($receipt!==substr($receivedAt,0,10)) $receivedAt=shipments_received_at($receipt);
            }
            $db->prepare('UPDATE op_warehouse_shipments SET warehouse_id=?,carrier=?,day=?,total_cents=?,arrived_at=?,ver=ver+1
                WHERE id=?')->execute([$warehouse,$carrier,$day,$total,$receivedAt,$id]);
            shipments_save_items($db,$id,$items);
            if ($received) {
                shipments_reconcile_inventory($db,['warehouse_id'=>$warehouse,'carrier'=>$carrier],shipments_lines($id),$shipment,$beforeItems);
            }
            if (isset($filter['warehouse'])) $filter['warehouse']=$warehouse;
        }
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        if ($error instanceof PDOException && str_contains($error->getMessage(),'FOREIGN KEY')) {
            throw new DomainException(tx('所选海外仓已变更，请刷新后重新选择。','The selected warehouse changed. Refresh the form and select it again.'));
        }
        throw $error;
    }
    if ($action==='delete') shipments_redirect(0,'deleted',$filter,$received);
    shipments_redirect($id,$action==='arrive'?'arrived':'record',$filter,$received || $action==='arrive');
}

function shipments_changed(): string
{
    return tx('订单已变更，请重新打开后操作。','This shipment has changed. Reopen it to continue.');
}

function shipments_save_items(PDO $db,int $id,array $items): void
{
    $db->prepare('DELETE FROM op_warehouse_shipment_lines WHERE shipment_id=?')->execute([$id]);
    $catalog = $db->prepare('INSERT INTO op_warehouse_catalog(name) VALUES(?) ON CONFLICT(name) DO NOTHING');
    $insert = $db->prepare('INSERT INTO op_warehouse_shipment_lines(shipment_id,product_id,quantity,freight_cents)
        SELECT ?,id,?,? FROM op_warehouse_catalog WHERE name=?');
    foreach ($items as $item) {
        $catalog->execute([$item['name']]);
        $insert->execute([$id,$item['quantity'],$item['freight_cents'],$item['name']]);
    }
}

function shipments_received_at(string $day): string
{
    return $day===date('Y-m-d') ? date('Y-m-d H:i:s') : $day;
}

function shipments_receive(PDO $db,array $shipment,string $day): void
{
    $id = (int)$shipment['id'];
    $items = shipments_lines($id);
    if (!$items) throw new DomainException(tx('这张订单没有商品明细。','This shipment has no product lines.'));
    shipments_reconcile_inventory($db,$shipment,$items);
    $db->prepare('UPDATE op_warehouse_shipments SET arrived_at=?,ver=ver+1 WHERE id=?')
        ->execute([shipments_received_at($day),$id]);
}

function shipments_reconcile_inventory(PDO $db,array $after,array $afterItems,array $before=[],array $beforeItems=[]): void
{
    $changes = [];
    foreach ($beforeItems as $item) {
        $changes[(int)$before['warehouse_id']][$item['name']] = -(int)$item['quantity'];
    }
    foreach ($afterItems as $item) {
        $warehouse = (int)$after['warehouse_id'];
        $name = $item['name'];
        $changes[$warehouse][$name] = ($changes[$warehouse][$name]??0)+(int)$item['quantity'];
    }
    $upsert = $db->prepare('INSERT INTO op_inventory(warehouse_id,name,on_hand,in_transit,planned,carrier)
        VALUES(?,?,?,0,0,?) ON CONFLICT(warehouse_id,name) DO UPDATE
        SET on_hand=op_inventory.on_hand+excluded.on_hand,ver=op_inventory.ver+1');
    $deduct = $db->prepare('UPDATE op_inventory SET on_hand=on_hand+?,ver=ver+1
        WHERE warehouse_id=? AND name=? AND on_hand>=?');
    foreach ($changes as $warehouse=>$items) {
        foreach ($items as $name=>$delta) {
            if ($delta>0) {
                $upsert->execute([$warehouse,(string)$name,$delta,$after['carrier']]);
            } elseif ($delta<0) {
                $deduct->execute([$delta,$warehouse,(string)$name,-$delta]);
                if ($deduct->rowCount()!==1) {
                    throw new DomainException(tx('当前库存不足以撤回这批入库数量。请核对后再修改或删除。','Current stock cannot cover this receipt adjustment. Verify inventory before editing or deleting.'));
                }
            }
        }
    }
}

require_once __DIR__.'/warehouse-views.php';
