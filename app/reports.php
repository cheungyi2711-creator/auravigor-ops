<?php
declare(strict_types=1);

function reports_context(): array
{
    $context = workspace_context();
    $account = $_GET['account'] ?? '';
    if (!workspace_can_report($context) || ($account !== '' && !$context['account'])) return [];
    return $context;
}

function reports_period_range(mixed $period, mixed $anchor): array
{
    if (!in_array($period, ['week','month'], true)) {
        throw new DomainException(tx('请选择周报或月报。', 'Choose a weekly or monthly report.'));
    }
    if (!is_string($anchor) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $anchor) || $anchor < '1900-01-01' || $anchor > '2199-12-31') {
        throw new DomainException(tx('请选择有效的报表日期。', 'Choose a valid report date.'));
    }
    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $anchor);
    if (!$date || $date->format('Y-m-d') !== $anchor) {
        throw new DomainException(tx('请选择有效的报表日期。', 'Choose a valid report date.'));
    }
    $start = $date->modify($period === 'week' ? 'monday this week' : 'first day of this month');
    return [$start, $start->modify($period === 'week' ? '+1 week' : '+1 month')];
}

function reports_default_date(string $channel, mixed $period): string
{
    return $channel==='tiktok' && $period==='week'
        ? (new DateTimeImmutable('monday last week'))->format('Y-m-d') : date('Y-m-d');
}

function reports_download(): never
{
    $context = reports_context();
    if (!$context) throw new DomainException(tx('请选择有效的业务板块和账号。', 'Choose a valid business area and account.'));
    $format = $_GET['format'] ?? '';
    $mime = match ($format) {
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'pdf' => 'application/pdf',
        default => throw new DomainException(tx('请选择 Excel 或 PDF。', 'Choose Excel or PDF.')),
    };
    $period = $_GET['period'] ?? 'week';
    [$start, $end] = reports_period_range($period, $_GET['date'] ?? reports_default_date($context['channel']['code'],$period));
    require_once __DIR__ . '/report-data.php';
    require_once __DIR__ . '/media-delivery.php';
    $report = report_data($context, $period, $start, $end);
    if ($format === 'xlsx') {
        require_once __DIR__ . '/report-xlsx.php';
        $bytes = report_xlsx($report);
    } else {
        require_once __DIR__ . '/report-pdf.php';
        $bytes = report_pdf($report);
    }
    $channel = $context['channel']['code'];
    $account = $context['account'];
    $slug = $account ? trim(preg_replace('/[^a-zA-Z0-9]+/', '-', $account['name']), '-') : 'all';
    if ($slug === '') $slug = 'account-' . $account['id'];
    $file = $channel . '-' . substr($slug, 0, 60) . '-' . $period . '-' . $start->format('Y-m-d') . '.' . $format;
    media_response($mime, $file, strlen($bytes), true);
    if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') echo $bytes;
    exit;
}

function reports_page(): void
{
    $context = reports_context();
    if (!$context) {
        http_response_code(404);
        echo '<div class="record-empty">', h(tx('找不到可导出报表的业务板块或账号。', 'This business area or account is unavailable for reporting.')), '</div>';
        return;
    }
    $channel = $context['channel'];
    $accounts = workspace_channel_accounts($channel);
    $selected = (int)($context['account']['id'] ?? 0);
    $period = ($_GET['period'] ?? '') === 'month' ? 'month' : 'week';
    $defaultDate = reports_default_date($channel['code'],$period);
    $date = is_string($_GET['date']??null) ? $_GET['date'] : $defaultDate;
    $spendScope = $channel['code']==='tiktok' && $selected ? ['channel'=>(int)$channel['id'],'account'=>$selected] : [];
    if ($spendScope && ($_GET['period']??null)==='week' && is_string($_GET['date']??null)) {
        try {
            [$spendWeek] = reports_period_range('week',$date);
            if ($spendWeek < new DateTimeImmutable('monday this week')) {
                $spendScope['date'] = $spendWeek->format('Y-m-d');
            }
        } catch (DomainException) {
            // An invalid report date leaves the ad-spend page on its default week.
        }
    }
    ?>
    <section class="record-panel">
        <div class="panel-head">
            <h2><?=tx('选择报表范围', 'Choose your report scope')?></h2>
            <?php if ($spendScope) {
                $store = $context['account']['name'];
                echo rec_link('ad-spend',tx('录入 '.$store.' 的周消耗','Enter weekly ad spend for '.$store),$spendScope,'record-button secondary');
            } ?>
        </div>
        <p class="record-hint"><?=tx('日期可选期间内任意一天。周报从周一到周日，月报按自然月。', 'Choose any date in the period. Weekly reports run Monday through Sunday. Monthly reports follow calendar months.')?></p>
        <form method="get" class="record-form">
            <input type="hidden" name="p" value="reports">
            <input type="hidden" name="channel" value="<?=h($channel['id'])?>">
            <div class="field-grid">
                <?php if ($accounts): ?>
                    <label class="field field-wide"><?=tx('报表范围', 'Report scope')?>
                        <select name="account">
                            <option value=""><?=h(workspace_channel_name($channel) . tx(' · 全部账号', ' · All accounts'))?></option>
                            <?php foreach ($accounts as $entry): ?>
                                <option value="<?=h($entry['id'])?>"<?= $selected === (int)$entry['id'] ? ' selected' : '' ?>><?=h($entry['name'])?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                <?php endif; ?>
                <label class="field"><?=tx('报表周期', 'Reporting period')?>
                    <select name="period">
                        <option value="week"<?= $period === 'week' ? ' selected' : '' ?>><?=tx('周报', 'Weekly report')?></option>
                        <option value="month"<?= $period === 'month' ? ' selected' : '' ?>><?=tx('月报', 'Monthly report')?></option>
                    </select>
                </label>
                <label class="field"><?=tx('期间内日期', 'Date within the period')?>
                    <input type="date" name="date" value="<?=h($date)?>" min="1900-01-01" max="2199-12-31" required>
                </label>
            </div>
            <div class="row-actions">
                <button type="submit" name="format" value="xlsx" class="record-button"><?=tx('下载 Excel', 'Download Excel')?></button>
                <button type="submit" name="format" value="pdf" class="record-button secondary"><?=tx('下载 PDF', 'Download PDF')?></button>
            </div>
        </form>
    </section>
    <?php
}
