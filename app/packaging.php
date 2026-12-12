<?php
declare(strict_types=1);

require_once __DIR__.'/warehouse.php';

function packaging_init(): void
{
    static $ready = false;
    if ($ready) return;
    warehouse_init();
    $costColumn = "SELECT 1 FROM pragma_table_info('op_warehouse_packaging') WHERE name='manual_freight_cents'";
    if (!rec_scalar($costColumn)) {
        $db = db();
        $db->exec('BEGIN IMMEDIATE');
        try {
            $db->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS op_warehouse_packaging (
    product_id INTEGER PRIMARY KEY REFERENCES op_warehouse_catalog(id) ON DELETE CASCADE,
    small_length_cm REAL CHECK(small_length_cm > 0),
    small_width_cm REAL CHECK(small_width_cm > 0),
    small_height_cm REAL CHECK(small_height_cm > 0),
    small_gross_kg REAL CHECK(small_gross_kg > 0),
    small_units INTEGER CHECK(small_units > 0),
    large_length_cm REAL CHECK(large_length_cm > 0),
    large_width_cm REAL CHECK(large_width_cm > 0),
    large_height_cm REAL CHECK(large_height_cm > 0),
    large_gross_kg REAL CHECK(large_gross_kg > 0),
    large_small_cartons INTEGER CHECK(large_small_cartons > 0),
    volume_divisor INTEGER CHECK(volume_divisor > 0),
    manual_freight_cents INTEGER CHECK(manual_freight_cents IS NULL OR (typeof(manual_freight_cents)='integer' AND manual_freight_cents >= 0)),
    ver INTEGER NOT NULL DEFAULT 1
);
SQL);
            if (!rec_scalar($costColumn)) {
                $db->exec("ALTER TABLE op_warehouse_packaging ADD COLUMN manual_freight_cents INTEGER
                    CHECK(manual_freight_cents IS NULL OR (typeof(manual_freight_cents)='integer' AND manual_freight_cents >= 0))");
            }
            $db->exec('COMMIT');
        } catch (Throwable $error) {
            $db->exec('ROLLBACK');
            throw $error;
        }
    }
    $ready = true;
}

function packaging_query(): string
{
    $names = warehouse_product_names_sql();
    return "SELECT COALESCE(c.name,n.name) AS name,
        p.small_length_cm,p.small_width_cm,p.small_height_cm,p.small_gross_kg,p.small_units,
        p.large_length_cm,p.large_width_cm,p.large_height_cm,p.large_gross_kg,p.large_small_cartons,
        p.volume_divisor,p.manual_freight_cents,COALESCE(p.ver,0) AS ver
        FROM ($names) n
        LEFT JOIN op_warehouse_catalog c ON c.name=n.name
        LEFT JOIN op_warehouse_packaging p ON p.product_id=c.id";
}

function packaging_products(): array
{
    packaging_init();
    return rec_all(packaging_query().' ORDER BY name COLLATE NOCASE');
}

function packaging_product(string $name): ?array
{
    packaging_init();
    return rec_one(packaging_query().' WHERE n.name COLLATE NOCASE=?',[$name]) ?: null;
}

function packaging_decimal(mixed $posted, string $label): ?float
{
    if (is_string($posted)) {
        $value = trim($posted);
        if ($value==='') return null;
        if (preg_match('/^\d{1,7}(?:\.\d{1,3})?$/D',$value) && (float)$value>0) return (float)$value;
    }
    throw new DomainException($label.tx('必须是大于 0 的数字，最多保留 3 位小数。',
        ' must be greater than zero and have up to 3 decimal places.'));
}

function packaging_input(): array
{
    $decimals = [
        'small_length_cm'=>tx('小箱长度','Small carton length'),
        'small_width_cm'=>tx('小箱宽度','Small carton width'),
        'small_height_cm'=>tx('小箱高度','Small carton height'),
        'small_gross_kg'=>tx('小箱毛重','Small carton gross weight'),
        'large_length_cm'=>tx('大箱长度','Large carton length'),
        'large_width_cm'=>tx('大箱宽度','Large carton width'),
        'large_height_cm'=>tx('大箱高度','Large carton height'),
        'large_gross_kg'=>tx('大箱毛重','Large carton gross weight'),
    ];
    $counts = [
        'small_units'=>tx('每小箱件数','Units per small carton'),
        'large_small_cartons'=>tx('每大箱的小箱数','Small cartons per large carton'),
        'volume_divisor'=>tx('体积系数','Dimensional divisor'),
    ];
    $values = [];
    foreach ($decimals as $field=>$label) {
        $values[$field] = packaging_decimal($_POST[$field]??'', $label);
    }
    foreach ($counts as $field=>$label) {
        $value = rec_parse_field(['label'=>$label,'type'=>'positive','required'=>false], $_POST[$field]??'');
        $values[$field] = $value==='' ? null : $value;
    }
    $values['manual_freight_cents'] = rec_parse_field([
        'label'=>tx('手填头程均价（RMB／件）','Manual first-mile freight (RMB per unit)'),
        'type'=>'money',
        'required'=>false,
    ],$_POST['manual_freight_cents']??'');
    return $values;
}

function packaging_changed(): string
{
    return tx('包装资料已变更，请重新打开后再编辑。','The packaging details have changed. Reopen the product to edit them.');
}

function packaging_post(): void
{
    if (($_POST['action']??null)!=='save') {
        throw new DomainException(tx('操作无效。','Invalid action.'));
    }
    $name = rec_parse_field(['label'=>tx('商品','Product'),'type'=>'text','required'=>true], $_POST['product']??'');
    $version = $_POST['ver']??null;
    if (!is_string($version) || !ctype_digit($version)) throw new DomainException(packaging_changed());
    $values = packaging_input();

    packaging_init();
    $db = db();
    $db->exec('BEGIN IMMEDIATE');
    try {
        $profile = packaging_product($name);
        if (!$profile || (int)$profile['ver']!==(int)$version) throw new DomainException(packaging_changed());
        $name = $profile['name'];
        $db->prepare('INSERT INTO op_warehouse_catalog(name) VALUES(?) ON CONFLICT(name) DO NOTHING')->execute([$name]);
        $product = rec_scalar('SELECT id FROM op_warehouse_catalog WHERE name=?',[$name]);
        $columns = implode(',', array_keys($values));
        $parameters = implode(',', array_fill(0,count($values)+1,'?'));
        $assignments = implode(',',array_map(static fn(string $column): string => "$column=excluded.$column",array_keys($values)));
        $db->prepare("INSERT INTO op_warehouse_packaging(product_id,$columns) VALUES($parameters)
            ON CONFLICT(product_id) DO UPDATE SET $assignments,ver=op_warehouse_packaging.ver+1")
            ->execute([$product,...array_values($values)]);
        $db->exec('COMMIT');
    } catch (Throwable $error) {
        $db->exec('ROLLBACK');
        throw $error;
    }

    header('Location: '.rec_url('packaging',['product'=>$name,'saved'=>'record']), true,303);
    exit;
}

function packaging_weight(array $profile, string $carton): array
{
    $length = $profile[$carton.'_length_cm']??null;
    $width = $profile[$carton.'_width_cm']??null;
    $height = $profile[$carton.'_height_cm']??null;
    $volume = $length!==null && $width!==null && $height!==null ? (float)$length*$width*$height : null;
    $divisor = $profile['volume_divisor']??null;
    $volumetric = $volume!==null && $divisor!==null ? $volume/$divisor : null;
    $gross = $profile[$carton.'_gross_kg']??null;
    $actual = $gross!==null ? (float)$gross : null;
    $chargeable = null;
    $mode = null;
    if ($actual!==null && $volumetric!==null) {
        $chargeable = max($actual,$volumetric);
        $same = abs($actual-$volumetric) <= 4*PHP_FLOAT_EPSILON*$chargeable;
        $mode = $same ? 'equal' : ($actual>$volumetric ? 'actual' : 'volumetric');
    }
    return ['actual_kg'=>$actual,'volume_cm3'=>$volume,'volumetric_kg'=>$volumetric,
        'chargeable_kg'=>$chargeable,'mode'=>$mode];
}

require_once __DIR__.'/packaging-views.php';
