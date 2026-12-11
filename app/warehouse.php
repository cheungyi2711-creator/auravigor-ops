<?php
declare(strict_types=1);

function warehouse_init(): void
{
    static $ready = false;
    if ($ready) return;
    records_init();
    if (!rec_scalar("SELECT 1 FROM sqlite_master WHERE type='table' AND name='op_warehouse_shipment_lines'")) {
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
    PRIMARY KEY (shipment_id, product_id)
) WITHOUT ROWID;
SQL);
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
    return rec_all('SELECT p.name,l.quantity FROM op_warehouse_shipment_lines l
        JOIN op_warehouse_catalog p ON p.id=l.product_id WHERE l.shipment_id=? ORDER BY p.name', [$id]);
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
    $rows = [];
    foreach ($names as $index=>$name) {
        if (!is_string($name) || !is_string($quantities[$index])) {
            throw new DomainException(tx('商品行无效。','Invalid product rows.'));
        }
        $rows[] = ['name'=>$name, 'quantity'=>$quantities[$index]];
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

function shipments_validated_items(): array
{
    $nameField = ['label'=>tx('商品','Product'), 'type'=>'text', 'required'=>true];
    $quantityField = ['label'=>tx('数量','Quantity'), 'type'=>'positive', 'required'=>true];
    $items = [];
    foreach (shipments_input_rows() as $row) {
        if (trim($row['name'])==='' && trim($row['quantity'])==='') continue;
        $name = rec_parse_field($nameField, $row['name']);
        $quantity = rec_parse_field($quantityField, $row['quantity']);
        $key = strtolower($name);
        if (isset($items[$key])) {
            throw new DomainException(tx('同一商品请填写在一行里。','Enter each product on one line.'));
        }
        $items[$key] = ['name'=>$name, 'quantity'=>$quantity];
    }
    if (!$items) throw new DomainException(tx('请至少填写一种商品及其数量。','Enter at least one product and its quantity.'));
    return $items;
}

function shipments_redirect(int $id, string $notice, bool $received=false): never
{
    $query = ['view'=>$id, 'saved'=>$notice]+shipments_filters();
    if ($received) $query['status']='received';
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
    if (!in_array($action,['add','edit','arrive'],true)) {
        throw new DomainException(tx('操作无效。','Invalid action.'));
    }
    $id = rec_unsigned($_POST['rid']??'');
    $ver = rec_unsigned($_POST['ver']??'');
    $key = '';
    if ($action!=='arrive') {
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
    $db->exec('BEGIN IMMEDIATE');
    try {
        if ($action==='arrive') {
            shipments_receive($db,$id,$ver);
        } elseif ($action==='add') {
            $existing = (int)rec_scalar('SELECT id FROM op_warehouse_shipments WHERE request_key=?',[$key]);
            if ($existing) {
                $db->exec('COMMIT');
                shipments_redirect($existing,'record');
            }
            $db->prepare('INSERT INTO op_warehouse_shipments(request_key,warehouse_id,carrier,day,total_cents)
                VALUES(?,?,?,?,?)')->execute([$key,$warehouse,$carrier,$day,$total]);
            $id = (int)$db->lastInsertId();
            shipments_save_items($db,$id,$items);
        } else {
            $update = $db->prepare('UPDATE op_warehouse_shipments SET warehouse_id=?,carrier=?,day=?,total_cents=?,ver=ver+1
                WHERE id=? AND ver=? AND arrived_at IS NULL');
            $update->execute([$warehouse,$carrier,$day,$total,$id,$ver]);
            if ($update->rowCount()!==1) throw new DomainException(shipments_changed());
            shipments_save_items($db,$id,$items);
        }
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        if ($error instanceof PDOException && str_contains($error->getMessage(),'FOREIGN KEY')) {
            throw new DomainException(tx('所选海外仓已变更，请刷新后重新选择。','The selected warehouse changed. Refresh the form and select it again.'));
        }
        throw $error;
    }
    shipments_redirect($id,$action==='arrive'?'arrived':'record',$action==='arrive');
}

function shipments_changed(): string
{
    return tx('订单已变更或已入库，请重新打开后查看。','This shipment changed or was received. Reopen it to continue.');
}

function shipments_save_items(PDO $db,int $id,array $items): void
{
    $db->prepare('DELETE FROM op_warehouse_shipment_lines WHERE shipment_id=?')->execute([$id]);
    $catalog = $db->prepare('INSERT INTO op_warehouse_catalog(name) VALUES(?) ON CONFLICT(name) DO NOTHING');
    $insert = $db->prepare('INSERT INTO op_warehouse_shipment_lines(shipment_id,product_id,quantity)
        SELECT ?,id,? FROM op_warehouse_catalog WHERE name=?');
    foreach ($items as $item) {
        $catalog->execute([$item['name']]);
        $insert->execute([$id,$item['quantity'],$item['name']]);
    }
}

function shipments_receive(PDO $db,int $id,int $ver): void
{
    $shipment = shipments_find($id);
    if (!$shipment) throw new DomainException(shipments_changed());
    if ($shipment['arrived_at']!==null) return;
    if ($ver!==(int)$shipment['ver']) throw new DomainException(shipments_changed());
    $items = shipments_lines($id);
    if (!$items) throw new DomainException(tx('这张订单没有商品明细。','This shipment has no product lines.'));

    $upsert = $db->prepare('INSERT INTO op_inventory(warehouse_id,name,on_hand,in_transit,planned,carrier)
        VALUES(?,?,?,0,0,?) ON CONFLICT(warehouse_id,name) DO UPDATE
        SET on_hand=op_inventory.on_hand+excluded.on_hand,ver=op_inventory.ver+1');
    foreach ($items as $item) {
        $upsert->execute([$shipment['warehouse_id'],$item['name'],$item['quantity'],$shipment['carrier']]);
    }
    $db->prepare('UPDATE op_warehouse_shipments SET arrived_at=?,ver=ver+1 WHERE id=?')
        ->execute([date('Y-m-d H:i:s'),$id]);
}

require_once __DIR__.'/warehouse-views.php';
