<?php
declare(strict_types=1);

require_once __DIR__.'/contact-fields.php';

function creator_contact_origins(): array
{
    return ['foreign'=>tx('国外达人','International'),'domestic'=>tx('国内达人','China')];
}

function creator_contact_day(int $shop,string $day): array
{
    return rec_one('SELECT * FROM op_creator_connections WHERE account_id=? AND day=?',[$shop,$day]);
}

function creator_first_deals(int $shop,string $day): array
{
    return array_column(rec_all('SELECT * FROM op_creator_collaborations
        WHERE account_id=? AND created_day=? AND contact_handle IS NOT NULL AND original_id IS NULL ORDER BY id',
        [$shop,$day]),null,'id');
}

function creator_contact_input(): array
{
    $rows=$_POST['contacts']??[];
    if (isset($_POST['contacts_json'])) {
        if (isset($_POST['contacts']) || !is_string($_POST['contacts_json'])) throw creator_stale();
        $rows=json_decode($_POST['contacts_json'],true,8);
    }
    if (!is_array($rows) || !array_is_list($rows) || count($rows)>100) {
        throw new DomainException(tx('请检查达人明细，每日最多填写 100 人。','Check the creator details. Enter up to 100 people per day.'));
    }
    return $rows;
}

function creator_contact_rows(int $shop,string $day,bool $posted): array
{
    if ($posted) {
        try { return creator_contact_input(); }
        catch (DomainException) { return []; }
    }
    $rows=[];
    foreach (creator_first_deals($shop,$day) as $deal) {
        $rows[]=[
            'id'=>$deal['id'],'ver'=>$deal['ver'],'origin'=>$deal['origin'],'handle'=>$deal['contact_handle'],
            'agreed_videos'=>$deal['agreed_videos'],'paid'=>$deal['fee_cents']===null?'no':'yes',
            'creator_paid'=>$deal['payment_method']===null?'no':'yes','payment_method'=>$deal['payment_method'],
            'fee_currency'=>$deal['fee_currency'],'fee_cents'=>$deal['fee_cents']===null?'':number_format($deal['fee_cents']/100,2,'.',''),
            'product_ids'=>creator_sample_product_ids($deal),
        ];
    }
    return $rows;
}

function creator_contact_handle(mixed $input): string
{
    $value=is_string($input)?trim($input):'';
    if (!preg_match('/^@?([a-z0-9._]{1,64})$/iD',$value,$match)) {
        throw new DomainException(tx('请填写有效的达人用户名。','Enter a valid creator username.'));
    }
    return '@'.$match[1];
}

function creator_deal_input(array $row,array $allowed,array $old=[]): array
{
    $parse=static fn($key,$type,$label,$choices=[])=>rec_parse_field(
        ['type'=>$type,'label'=>$label,'choices'=>$choices,'required'=>true],$row[$key]??'');
    $handle=creator_contact_handle($row['handle']??null);
    $origin=$parse('origin','enum',tx('达人地区','Creator location'),creator_contact_origins());
    $agreed=$parse('agreed_videos','positive',tx('约定视频数量','Agreed videos'));
    $paid=$parse('paid','enum',tx('是否付费','Payment'),creator_payment_choices());
    $fee=null;
    $currency=$origin==='domestic'?'CNY':'USD';
    if ($paid==='yes') {
        $currency=$parse('fee_currency','enum',tx('付费币种','Currency'),creator_fee_currencies());
        $fee=$parse('fee_cents','amount',tx('付费金额','Payment amount'));
    }
    $method=creator_payout_input($row,$fee,$old);
    $products=creator_checked_products($row['product_ids']??[],$allowed);
    if (!$products) throw new DomainException(tx('请至少选择一款寄样产品。','Select at least one sample product.'));
    return compact('handle','origin','agreed','currency','fee','method','products');
}

function creator_has_repeats(int $id): bool
{
    return (bool)rec_scalar('SELECT 1 FROM op_creator_collaborations WHERE original_id=? LIMIT 1',[$id]);
}

function creator_repeat_conflict(): DomainException
{
    return new DomainException(tx('已有追加合作，请先处理追加记录，再更改首单达人或删除首单。',
        'Resolve repeat collaborations before changing the original creator or deleting the first collaboration.'));
}

function creator_write_deal(int $shop,string $day,array $data,array $old=[],?int $original=null,?string $key=null): void
{
    $db=db();
    $values=[$day,$data['handle'],$data['origin'],$data['agreed'],$data['fee'],$data['currency'],$data['method'],$data['products'][0]];
    if (!$old) {
        $no=$original ? 1+max(1,(int)rec_scalar('SELECT MAX(deal_no) FROM op_creator_collaborations WHERE original_id=?',[$original])) : 1;
        $insert=$db->prepare('INSERT INTO op_creator_collaborations
            (created_day,contact_handle,origin,agreed_videos,fee_cents,fee_currency,payment_method,product_id,account_id,original_id,deal_no,registered_at,request_key)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?) ON CONFLICT(account_id,request_key) DO NOTHING');
        $insert->execute([...$values,$shop,$original,$no,date('Y-m-d H:i:s'),$key??bin2hex(random_bytes(16))]);
        if (!$insert->rowCount()) return;
        $id=(int)$db->lastInsertId();
    } else {
        $id=(int)$old['id'];
        if ($old['contact_handle']!==$data['handle'] && creator_has_repeats($id)) throw creator_repeat_conflict();
        if (($old['recovered_day']!==null && $old['recovered_day']<$day)
            || rec_scalar('SELECT 1 FROM op_creator_collaborations WHERE original_id=? AND created_day<?',[$id,$day])) {
            throw new DomainException(tx('合作日期不能晚于已登记的发布或追加合作日期。','The date must not follow a publication or repeat collaboration.'));
        }
        $db->prepare('UPDATE op_creator_collaborations SET created_day=?,contact_handle=?,origin=?,agreed_videos=?,
            fee_cents=?,fee_currency=?,payment_method=?,product_id=?,ver=ver+1 WHERE id=? AND account_id=?')->execute([...$values,$id,$shop]);
    }
    creator_replace_sample_products($id,$data['products']);
    reimbursement_sync_creator($id,$old);
}

function creator_sync_contact_count(int $shop,string $day,int $count): void
{
    db()->prepare('INSERT INTO op_creator_connections(account_id,day,connected,ver) VALUES(?,?,?,?)
        ON CONFLICT(account_id,day) DO UPDATE SET connected=excluded.connected,ver=excluded.ver')
        ->execute([$shop,$day,$count,random_int(1,PHP_INT_MAX)]);
    db()->prepare('UPDATE op_tiktok_daily_records SET connected_creators=?,ver=? WHERE account_id=? AND day=? AND connected_creators IS NOT ?')
        ->execute([$count,random_int(1,PHP_INT_MAX),$shop,$day,$count]);
}

function creator_remove_deal(array $row,bool $individual): void
{
    $id=(int)$row['id'];
    $shop=(int)$row['account_id'];
    if (creator_has_repeats($id)) throw creator_repeat_conflict();
    if (!$individual && ($row['shipped'] || $row['videos'])) {
        throw new DomainException(tx('这条合作已有寄样或发布记录，如需移除请在合作跟进中逐条确认删除。',
            'This collaboration has a shipment or publication. Delete it separately in collaboration follow-up.'));
    }
    reimbursement_remove_creator($id);
    db()->prepare('DELETE FROM op_creator_collaborations WHERE id=? AND account_id=?')->execute([$id,$shop]);
    if ($individual && !$row['original_id']) {
        creator_sync_contact_count($shop,$row['created_day'],count(creator_first_deals($shop,$row['created_day'])));
    }
}

function creator_remove_contacts(array $scope): void
{
    $day=creator_actual_day('observed_day',tx('日期','Date'));
    $shop=$scope['account'];
    $daily=tiktok_daily_find($shop,$day);
    if (isset($daily['connected_creators'])) throw creator_stale();
    foreach (creator_first_deals($shop,$day) as $deal) creator_remove_deal($deal,false);
    creator_delete_day($shop);
}

// Called inside the same write transaction by both forms. Only first deals count as contacts.
function creator_save_contacts(array $scope,string $day,int $count,bool $fromDaily=false): void
{
    $shop=$scope['account'];
    $version=rec_unsigned($_POST['observed_ver']??'');
    $original=$fromDaily?$day:creator_actual_day('observed_day',tx('原记录日期','Original date'));
    $connection=creator_contact_day($shop,$original);
    $daily=tiktok_daily_find($shop,$original);
    if ($version!==(int)($connection['ver']??0) || (!$fromDaily &&
        rec_unsigned($_POST['observed_daily_ver']??'')!==(int)($daily['ver']??0))) throw creator_stale();
    $move=$day!==$original;
    if ($move && (creator_contact_day($shop,$day) || isset(tiktok_daily_find($shop,$day)['connected_creators']))) {
        throw new DomainException(tx('这一天已有记录，请打开对应日期再修改。','Open the existing record for this date to edit it.'));
    }
    $old=creator_first_deals($shop,$original);
    $current=$daily['connected_creators']??$connection['connected']??null;
    $rows=creator_contact_input();
    if (!$old && !$rows && $current!==null && $count===(int)$current && !$move) return;
    if (($count || $old) && ($_POST['contacts_complete']??'')!=='1') throw creator_stale();
    if (count($rows)!==$count) {
        throw new DomainException(tx("请填完整 {$count} 位达人的建联明细。","Complete the details for all {$count} contacts."));
    }
    $products=rec_rel_options('product',$scope);
    $seen=[];
    $validated=[];
    foreach ($rows as $index=>$row) {
        if (!is_array($row)) throw creator_stale();
        $id=rec_unsigned($row['id']??0);
        if ($id && (!isset($old[$id]) || (int)$old[$id]['ver']!==rec_unsigned($row['ver']??0))) throw creator_stale();
        try {
            $data=creator_deal_input($row,$products,$old[$id]??[]);
            $handle=strtolower($data['handle']);
            if (isset($seen[$handle])) throw new DomainException(tx('同一位达人只能登记一次。','Duplicate creator username.'));
            $seen[$handle]=true;
            if (rec_scalar('SELECT 1 FROM op_creator_collaborations WHERE account_id=? AND contact_handle=? COLLATE NOCASE
                AND original_id IS NULL AND id<>?',[$shop,$handle,$id])) {
                throw new DomainException(tx('本店已建联这位达人，请在合作跟进中选择「追加合作」。',
                    'This creator is already in this shop. Use Add collaboration in follow-up.'));
            }
            if (rec_scalar("SELECT 1 FROM op_creator_collaborations w JOIN op_creators c ON c.id=w.creator_id AND c.account_id=w.account_id
                WHERE w.account_id=? AND lower(ltrim(trim(COALESCE(NULLIF(c.handle,''),c.name)),'@'))=?",[$shop,substr($handle,1)])) {
                throw new DomainException(tx('本店已与这位达人合作，请在合作跟进中选择「追加合作」。','Use Add collaboration for this existing creator in this shop.'));
            }
            $validated[]=[$data,$old[$id]??[]];
            unset($old[$id]);
        } catch (DomainException $e) {
            $number=$index+1;
            throw new DomainException(tx("第 {$number} 位达人 · ","Creator {$number} · ").$e->getMessage());
        }
    }
    foreach ($old as $row) creator_remove_deal($row,false);
    foreach ($validated as [$data,$prior]) creator_write_deal($shop,$day,$data,$prior);
    if ($move && $connection) {
        creator_delete_day($shop);
        db()->prepare('UPDATE op_tiktok_daily_records SET connected_creators=0,ver=? WHERE account_id=? AND day=?')
            ->execute([random_int(1,PHP_INT_MAX),$shop,$original]);
    }
    creator_sync_contact_count($shop,$day,$count);
}

function creator_deal(int $shop,int $id): array
{
    return rec_one("SELECT w.*,COALESCE(w.contact_handle,NULLIF(c.handle,''),c.name) creator_name
        FROM op_creator_collaborations w LEFT JOIN op_creators c ON c.id=w.creator_id AND c.account_id=w.account_id
        WHERE w.account_id=? AND w.id=?",[$shop,$id]);
}

// Older directory-linked deals can also have an agreed count and a publication log.
function creator_has_publication_log(array $deal): bool
{
    return isset($deal['agreed_videos'],$deal['product_id']);
}

function creator_publication_rows(int $id): array
{
    return rec_all('SELECT recovered_day AS day,videos FROM op_creator_publications WHERE id=? ORDER BY recovered_day',[$id]);
}

function creator_save_publications(array $deal): void
{
    $id=(int)$deal['id'];
    $published=creator_field('recovered','enum',tx('发布状态','Publication status'),true,creator_return_choices());
    $totals=[];
    if ($published==='yes') {
        $days=$_POST['publish_day']??[];
        $values=$_POST['publish_units']??[];
        if (!is_array($days) || !is_array($values) || !$days || !array_is_list($days) || !array_is_list($values)
            || count($days)!==count($values) || ($_POST['publications_complete']??'')!=='1') {
            throw new DomainException(tx('请填写完整的发布日期和数量。','Enter a publication date and count for each row.'));
        }
        foreach ($days as $i=>$value) {
            $date=tiktok_daily_validate_day($value);
            if ($date<$deal['created_day']) throw new DomainException(tx('发布日期不能早于这次合作日期。','A publication cannot precede this collaboration.'));
            $units=rec_parse_field(['type'=>'positive','label'=>tx('发布数量','Published videos'),'required'=>true],$values[$i]);
            $totals[$date]=($totals[$date]??0)+$units;
        }
        if (array_sum($totals)>9999999) throw new DomainException(tx('请检查发布数量。','Check the video counts.'));
        ksort($totals);
    }
    $first=array_key_first($totals);
    $db=db();
    $db->prepare('UPDATE op_creator_collaborations SET recovered_day=?,videos=?,ver=ver+1 WHERE id=?')
        ->execute([$first,$totals[$first]??0,$id]);
    $db->prepare('DELETE FROM op_creator_extra_publications WHERE collaboration_id=?')->execute([$id]);
    $insert=$db->prepare('INSERT INTO op_creator_extra_publications(collaboration_id,day,units) VALUES(?,?,?)');
    foreach ($totals as $date=>$units) if ($date!==$first) $insert->execute([$id,$date,$units]);
}

function creator_deal_post(array $scope,string $action): void
{
    $shop=$scope['account'];
    $deal=creator_deal($shop,rec_unsigned($_POST['rid']??0));
    if (!$deal || (int)$deal['ver']!==rec_unsigned($_POST['ver']??0)) throw creator_stale();
    $id=(int)$deal['id'];
    $original=(int)($deal['original_id']??$id);
    $first=$original===$id?$deal:creator_deal($shop,$original);
    if (!$first || ($action==='deal-edit' && $deal['contact_handle']===null)) throw creator_stale();
    if ($action==='publication-save') {
        if (!creator_has_publication_log($deal)) throw creator_stale();
        creator_save_publications($deal);
    } else {
        $day=creator_actual_day('created_day',tx('合作日期','Collaboration date'));
        if ($day<$first['created_day'] || ($action==='deal-edit' && $id===$original && $day!==$deal['created_day'])) {
            throw new DomainException(tx('请检查合作日期，首单日期请在每日建联中修改。','Check the date. Change the first date in daily contacts.'));
        }
        $row=$_POST;
        $row['handle']=$deal['contact_handle']??$first['creator_name'];
        $data=creator_deal_input($row,rec_rel_options('product',$scope),$action==='deal-edit'?$deal:[]);
        $shipped=creator_field('shipped','enum',tx('寄样状态','Sample status'),true,creator_shipment_choices())==='yes'?1:0;
        if ($action==='repeat-add') {
            $key=$_POST['request_key']??'';
            if (!is_string($key) || !preg_match('/^[a-f0-9]{32}$/D',$key)) throw creator_stale();
            if (rec_scalar('SELECT 1 FROM op_creator_collaborations WHERE account_id=? AND request_key=?',[$shop,$key])) return;
            creator_write_deal($shop,$day,$data,[],$original,$key);
            $id=(int)rec_scalar('SELECT id FROM op_creator_collaborations WHERE account_id=? AND request_key=?',[$shop,$key]);
        } else {
            creator_write_deal($shop,$day,$data,$deal);
        }
        db()->prepare('UPDATE op_creator_collaborations SET shipped=? WHERE id=? AND account_id=?')->execute([$shipped,$id,$shop]);
    }
    // Invalidate open batch forms even if an edited contact is omitted from the next submission.
    if ($first['contact_handle']!==null) {
        db()->prepare('UPDATE op_creator_connections SET ver=? WHERE account_id=? AND day=?')
            ->execute([random_int(1,PHP_INT_MAX),$shop,$first['created_day']]);
    }
}
