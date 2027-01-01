<?php
function ui_icon_svg(string $name): string {
    $icons = [
        'dashboard' => '<rect x="3" y="3" width="8" height="8" rx="2"/><rect x="13" y="3" width="8" height="5" rx="2"/><rect x="13" y="10" width="8" height="11" rx="2"/><rect x="3" y="13" width="8" height="8" rx="2"/>',
        'whatsapp' => '<path d="M20.2 11.6a8.3 8.3 0 0 1-12.3 7.2L3 20l1.2-4.5a8.3 8.3 0 1 1 16-3.9Z"/><path d="M8.2 7.8c.3-.6.7-.6 1-.6h.5l.8 1.9c.1.3 0 .6-.3.9l-.5.5a7 7 0 0 0 3.2 3.2l.5-.5c.2-.3.5-.4.8-.2l1.8.8v.5c0 .4-.1.8-.5 1-1 .6-2.1.5-3.3-.1-2.4-1.2-4.1-2.9-5.2-5.2-.5-.9-.4-1.7.2-2.2Z"/>',
        'history' => '<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3.5 2"/><path d="M4.5 4.5v4h4"/>',
        'connections' => '<circle cx="5" cy="6" r="2"/><circle cx="19" cy="18" r="2"/><circle cx="19" cy="6" r="2"/><path d="M7 6h6a4 4 0 0 1 4 4v6"/><path d="M17 6h-1"/>',
        'sources' => '<path d="M4 8.5a11 11 0 0 1 16 0"/><path d="M7 11.5a7 7 0 0 1 10 0"/><path d="M10 14.5a3 3 0 0 1 4 0"/><circle cx="12" cy="18" r="1"/>',
        'destinations' => '<path d="M20 4 9.5 14.5"/><path d="m20 4-6.5 16-4-7.5L2 8.5 20 4Z"/>',
        'import' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/><path d="M14 2v6h6"/><path d="M12 18v-6"/><path d="m9.5 14.5 2.5-2.5 2.5 2.5"/>',
        'settings' => '<path d="M12 8.5a3.5 3.5 0 1 0 0 7 3.5 3.5 0 0 0 0-7Z"/><path d="m19.4 15 .1.1 1.2.9-1.2 2.1-1.4-.6a8 8 0 0 1-1.6.9l-.2 1.5h-2.5l-.3-1.5a8 8 0 0 1-1.7-.9l-1.4.6-1.2-2.1 1.2-.9a7 7 0 0 1 0-1.9l-1.2-.9 1.2-2.1 1.4.6a8 8 0 0 1 1.7-.9l.3-1.5h2.5l.2 1.5a8 8 0 0 1 1.6.9l1.4-.6 1.2 2.1-1.2.9a7 7 0 0 1-.1 1.8Z" transform="translate(-1 -1) scale(.96)"/>',
        'broadcast' => '<path d="M5 8.5a10 10 0 0 1 14 0"/><path d="M8 11.5a6 6 0 0 1 8 0"/><path d="M10.5 14.5a2.5 2.5 0 0 1 3 0"/><circle cx="12" cy="18" r="1"/>',
        'shield' => '<path d="M12 3 20 6v5c0 5-3.4 8.4-8 10-4.6-1.6-8-5-8-10V6l8-3Z"/><path d="m8.5 12 2.2 2.2 4.8-4.8"/>',
        'route' => '<circle cx="5" cy="5" r="2"/><circle cx="19" cy="19" r="2"/><path d="M7 5h5a4 4 0 0 1 4 4v6a4 4 0 0 0 3 4"/><path d="M16 5h3v3"/>',
        'send' => '<path d="m21 3-7.5 18-3.8-7.7L2 9.5 21 3Z"/><path d="M21 3 9.7 13.3"/>',
        'check' => '<circle cx="12" cy="12" r="9"/><path d="m8 12 2.5 2.5L16 9"/>',
        'alert' => '<path d="M10.3 4.5 2.8 18a2 2 0 0 0 1.8 3h14.8a2 2 0 0 0 1.8-3L13.7 4.5a2 2 0 0 0-3.4 0Z"/><path d="M12 9v4"/><path d="M12 17h.01"/>',
    ];
    $paths = $icons[$name] ?? $icons['dashboard'];
    return '<svg class="icon-svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">'.$paths.'</svg>';
}

function page_header(string $title): void {
    $currentPage = basename((string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $isLoggedIn = !empty($_SESSION['admin_id']);
    $navigation = [
        'Overview' => [
            ['Dashboard', 'index.php', 'dashboard'],
            ['WhatsApp workspace', 'whatsapp.php', 'whatsapp'],
            ['Facebook watcher', 'facebook-watcher.php', 'sources'],
            ['AI Check', 'ai-check.php', 'shield'],
            ['Publishing history', 'history.php', 'history'],
        ],
        'Channel setup' => [
            ['Connections', 'connections.php', 'connections'],
            ['Sources', 'sources.php', 'sources'],
            ['Destinations', 'destination.php', 'destinations'],
        ],
        'Other tools' => [
            ['Manual Facebook import', 'facebook-import.php', 'import'],
            ['Settings', 'settings.php', 'settings'],
        ],
    ];
    ?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="theme-color" content="#f4f7fb">
  <title><?=h($title)?> · ChannelBridge</title>
  <style>
    :root {
      color-scheme: light;
      --page: #f3f6fb;
      --surface: #ffffff;
      --surface-soft: #f8faff;
      --ink: #17243b;
      --muted: #68778f;
      --line: #e2e8f1;
      --navy: #14213d;
      --navy-soft: #223253;
      --blue: #3568e8;
      --blue-dark: #2856cb;
      --green: #0f8b69;
      --red: #c33f4b;
      --amber: #99660a;
      --whatsapp: #16835d;
      --whatsapp-soft: #eaf8f1;
      --shadow: 0 10px 28px rgba(31, 48, 77, .055);
    }
    * { box-sizing: border-box; }
    body { margin: 0; background: var(--page); color: var(--ink); font: 14px/1.55 Inter, "Segoe UI", system-ui, Arial, sans-serif; }
    a { color: var(--blue); text-decoration: none; }
    a:hover { color: var(--blue-dark); }
    button, input, select, textarea { font: inherit; }
    .app-shell { display: grid; grid-template-columns: 252px minmax(0, 1fr); min-height: 100vh; }
    .app-shell.logged-out { grid-template-columns: 1fr; }
    .app-shell.logged-out .sidebar { display: none; }
    .sidebar { position: sticky; top: 0; display: flex; min-width: 0; flex-direction: column; height: 100vh; padding: 26px 16px 18px; background: linear-gradient(180deg, #14213d 0%, #101b32 100%); color: #eef3ff; }
    .brand { display: flex; align-items: center; gap: 11px; padding: 0 10px; color: #fff; font-size: 19px; font-weight: 780; letter-spacing: -.35px; }
    .brand-mark { display: grid; width: 35px; height: 35px; place-items: center; border-radius: 11px; background: linear-gradient(145deg, #5c86ff, #3568e8); color: #fff; font-size: 16px; font-weight: 800; box-shadow: 0 5px 14px rgba(53, 104, 232, .3); }
    .brand-name { color: #fff; }
    .brand-name > span { color: #93afff; }
    .sidebar-caption { margin: 7px 10px 26px; color: #9cacc8; font-size: 11px; letter-spacing: .12em; text-transform: uppercase; }
    .nav-label { margin: 0 10px 9px; color: #8596b4; font-size: 10px; font-weight: 750; letter-spacing: .13em; text-transform: uppercase; }
    .nav-group { margin: 0 0 21px; }
    .main-nav { display: grid; min-width: 0; gap: 5px; }
    .main-nav a { display: flex; align-items: center; gap: 12px; min-height: 42px; padding: 8px 11px; border: 1px solid transparent; border-radius: 9px; color: #c7d2e7; font-weight: 570; transition: background .15s ease, color .15s ease; }
    .main-nav a:hover { background: rgba(255,255,255,.07); color: #fff; }
    .main-nav a.active { border-color: rgba(141, 170, 255, .18); background: rgba(87, 124, 221, .19); color: #fff; }
    .nav-icon { display: grid; width: 34px; height: 34px; flex: 0 0 34px; place-items: center; border-radius: 11px; background: rgba(255,255,255,.075); color: #b8c9ff; transition: background .15s ease, color .15s ease; }
    .icon-svg { display: block; width: 19px; height: 19px; }
    .main-nav a.active .nav-icon { background: #5279e4; color: #fff; }
    .main-nav a.whatsapp-link .nav-icon { background: rgba(31, 177, 115, .18); color: #79e1ad; }
    .main-nav a.whatsapp-link.active .nav-icon { background: #16835d; color: #fff; }
    .sidebar-bottom { margin-top: auto; padding: 14px 10px 2px; border-top: 1px solid rgba(255,255,255,.11); color: #92a2be; font-size: 12px; }
    .sidebar-bottom a { color: #cbd6e9; }
    .main-area { min-width: 0; }
    .topbar { display: flex; min-height: 68px; align-items: center; justify-content: space-between; gap: 16px; padding: 0 34px; border-bottom: 1px solid var(--line); background: rgba(255,255,255,.82); }
    .topbar-kicker { color: var(--muted); font-size: 11px; font-weight: 750; letter-spacing: .12em; text-transform: uppercase; }
    .topbar-tag { display: inline-flex; align-items: center; gap: 8px; padding: 6px 10px; border: 1px solid var(--line); border-radius: 99px; background: var(--surface); color: #596980; font-size: 12px; font-weight: 650; }
    .topbar-dot { width: 7px; height: 7px; border-radius: 50%; background: var(--green); }
    .topbar-tag .topbar-dot { background: #96a3b8; }
    .page-content { width: min(1460px, 100%); margin: 0 auto; padding: 31px 34px 42px; }
    h1 { margin: 0 0 6px; color: var(--ink); font-size: clamp(24px, 3vw, 31px); font-weight: 760; letter-spacing: -.75px; line-height: 1.2; }
    h2 { margin: 0 0 14px; color: var(--ink); font-size: 17px; font-weight: 710; letter-spacing: -.2px; }
    h3 { margin: 0 0 10px; font-size: 14px; }
    p { margin: 8px 0; }
    .page-intro { margin: 0 0 22px; color: var(--muted); font-size: 14px; }
    .hero { display: flex; align-items: flex-start; justify-content: space-between; gap: 24px; margin: 0 0 22px; padding: 28px 30px; border: 1px solid #d8e6e1; border-radius: 24px; background: radial-gradient(ellipse at 90% 0%, rgba(87, 190, 145, .15), transparent 42%), linear-gradient(120deg, #fff 0%, #f5fbf7 100%); box-shadow: var(--shadow); }
    .hero h1 { margin-bottom: 8px; }
    .hero-copy { max-width: 720px; }
    .eyebrow { margin-bottom: 8px; color: var(--whatsapp); font-size: 10px; font-weight: 800; letter-spacing: .14em; text-transform: uppercase; }
    .hero .page-intro { margin-bottom: 0; }
    .hero-actions { display: flex; flex: 0 0 auto; align-items: center; gap: 8px; flex-wrap: wrap; }
    .hero-status { display: inline-flex; align-items: center; gap: 8px; padding: 8px 11px; border: 1px solid #d9e7e1; border-radius: 99px; background: rgba(255,255,255,.86); color: #34594a; font-size: 12px; font-weight: 750; white-space: nowrap; }
    .hero-status .topbar-dot { background: #9aa8a0; }
    .hero-status.is-connected .topbar-dot { background: var(--whatsapp); box-shadow: 0 0 0 3px rgba(22,131,93,.12); }
    .hero-status.is-warning .topbar-dot { background: #d09323; }
    .section-nav { display: flex; align-items: center; gap: 7px; margin: 0 0 20px; padding: 7px; overflow-x: auto; border: 1px solid var(--line); border-radius: 11px; background: rgba(255,255,255,.75); }
    .section-nav a { flex: 0 0 auto; padding: 7px 10px; border-radius: 7px; color: #53627a; font-size: 12px; font-weight: 680; }
    .section-nav a:hover { background: #eef4f1; color: var(--whatsapp); }
    .steps { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 11px; margin: 0 0 20px; }
    .step-card { position: relative; min-width: 0; padding: 15px; border: 1px solid var(--line); border-radius: 12px; background: #fff; }
    .dashboard-status .status-item { border-radius: 16px; }
    .dashboard-panel { border-radius: 22px; }
    .dashboard-metrics { grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 14px; }
    .dashboard-metric { position: relative; display: flex; min-height: 166px; flex-direction: column; overflow: hidden; padding: 20px; border: 1px solid #e6eaf0; border-radius: 23px; background: radial-gradient(circle at 100% 0, rgba(82, 121, 228, .08), transparent 39%), #fff; box-shadow: 0 12px 30px rgba(31, 48, 77, .065); transition: transform .18s ease, box-shadow .18s ease, border-color .18s ease; }
    .dashboard-metric:hover { transform: translateY(-3px); border-color: #d7dfeb; box-shadow: 0 17px 36px rgba(31, 48, 77, .105); }
    .dashboard-metric-top { display: flex; align-items: center; justify-content: space-between; gap: 10px; }
    .dashboard-metric .metric-label { color: #55657c; font-size: 12px; font-weight: 700; }
    .metric-icon { display: grid; width: 46px; height: 46px; flex: 0 0 46px; place-items: center; border-radius: 16px; }
    .metric-icon .icon-svg { width: 21px; height: 21px; }
    .tone-blue { background: #edf2ff; color: #4268d4; }
    .tone-green { background: #e9f8f0; color: #16835d; }
    .tone-teal { background: #e8f7f6; color: #15817c; }
    .tone-violet { background: #f1edff; color: #7658c9; }
    .tone-amber { background: #fff5e3; color: #a76b08; }
    .tone-rose { background: #fff0f1; color: #c04758; }
    .dashboard-metric .metric { margin-top: auto; padding-top: 15px; font-size: 36px; letter-spacing: -1.2px; }
    .metric-hint { display: block; margin-top: 4px; color: #8995a8; font-size: 11px; }
    .step-number { display: grid; width: 25px; height: 25px; margin-bottom: 9px; place-items: center; border-radius: 8px; background: var(--whatsapp-soft); color: var(--whatsapp); font-size: 12px; font-weight: 800; }
    .step-card strong { display: block; margin-bottom: 4px; color: var(--ink); font-size: 12px; }
    .step-card p { margin: 0; color: var(--muted); font-size: 11px; line-height: 1.45; }
    .step-card a { display: inline-block; margin-top: 8px; font-size: 11px; font-weight: 750; }
    .status-strip { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; margin: 0 0 18px; }
    .status-item { min-width: 0; padding: 12px 14px; border: 1px solid var(--line); border-radius: 10px; background: #fff; }
    .status-item span { display: block; margin-bottom: 2px; color: var(--muted); font-size: 10px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; }
    .status-item strong { display: block; overflow: hidden; color: var(--ink); font-size: 12px; text-overflow: ellipsis; white-space: nowrap; }
    .panel-heading { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; }
    .panel-heading p { margin: -7px 0 13px; }
    .panel-subtitle { margin: -7px 0 14px; color: var(--muted); font-size: 12px; }
    .disclosure { padding: 0; }
    .disclosure > summary { padding: 19px 21px; color: var(--ink); font-size: 14px; font-weight: 730; cursor: pointer; list-style-position: inside; }
    .disclosure[open] > summary { border-bottom: 1px solid var(--line); }
    .disclosure-content { padding: 20px; }
    .connector-qr { display: block; width: min(280px, 100%); height: auto; margin: 14px 0; padding: 8px; border: 1px solid var(--line); border-radius: 12px; background: #fff; }
    .whatsapp-panel { border-color: #d8e8df; }
    .whatsapp-panel h2 { display: flex; align-items: center; gap: 8px; }
    .whatsapp-panel h2:before { width: 7px; height: 7px; border-radius: 50%; background: var(--whatsapp); content: ""; }
    .top { display: flex; align-items: center; justify-content: space-between; gap: 14px; flex-wrap: wrap; }
    .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 15px; }
    .grid.channel-forms { grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); }
    .panel { min-width: 0; margin: 0 0 18px; padding: 21px; overflow-x: auto; border: 1px solid var(--line); border-radius: 14px; background: var(--surface); box-shadow: var(--shadow); }
    .metric-card { min-height: 116px; padding: 19px 20px; border: 1px solid var(--line); border-radius: 14px; background: var(--surface); box-shadow: var(--shadow); }
    .metric-label { color: var(--muted); font-size: 12px; font-weight: 650; }
    .metric { margin-top: 7px; color: var(--ink); font-size: 30px; font-weight: 780; letter-spacing: -.8px; line-height: 1.15; }
    .muted, small { color: var(--muted); }
    small { font-size: 12px; overflow-wrap: anywhere; }
    label { display: block; margin: 11px 0 5px; color: #41516a; font-size: 12px; font-weight: 680; }
    input, textarea, select { width: 100%; margin: 5px 0 13px; padding: 10px 12px; border: 1px solid #d5deeb; border-radius: 8px; outline: none; background: #fff; color: var(--ink); transition: border-color .15s ease, box-shadow .15s ease; }
    input:focus, textarea:focus, select:focus { border-color: #7d9df1; box-shadow: 0 0 0 3px rgba(53,104,232,.12); }
    input[type="checkbox"], input[type="radio"] { width: auto; margin: 0; accent-color: var(--blue); }
    button { cursor: pointer; }
    .btn { display: inline-flex; min-height: 37px; align-items: center; justify-content: center; gap: 7px; padding: 8px 12px; border: 1px solid #d5deeb; border-radius: 8px; background: #fff; color: #30425d; font-size: 12px; font-weight: 700; white-space: nowrap; transition: background .15s ease, border-color .15s ease, transform .15s ease; }
    .btn:hover { border-color: #b8c7dc; background: #f5f8fc; }
    .btn:active { transform: translateY(1px); }
    .btn.primary { border-color: var(--blue); background: var(--blue); color: #fff; }
    .btn.primary:hover { border-color: var(--blue-dark); background: var(--blue-dark); }
    .btn.danger { border-color: #f0c8cc; background: #fff7f7; color: var(--red); }
    .btn.danger:hover { border-color: #e8a9b0; background: #fff0f1; }
    .actions { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
    .table { width: 100%; min-width: 690px; border-collapse: collapse; }
    .table th, .table td { padding: 12px 11px; border-bottom: 1px solid #edf1f6; text-align: left; vertical-align: top; }
    .table th { background: #f8faff; color: #64738a; font-size: 10px; font-weight: 760; letter-spacing: .085em; text-transform: uppercase; white-space: nowrap; }
    .table td { color: #35445c; font-size: 12px; }
    .table tr:last-child td { border-bottom: 0; }
    .table td:first-child { color: var(--ink); font-weight: 650; }
    .pill, .status { display: inline-flex; align-items: center; gap: 5px; padding: 4px 9px; border: 1px solid #e1e7f0; border-radius: 99px; background: #f4f6fa; color: #53627a; font-size: 11px; font-weight: 700; white-space: nowrap; }
    .status-good, .pill.connected { border-color: #c8eadf; background: #eefaf5; color: #08734f; }
    .status-warn { border-color: #f2dfb6; background: #fff9eb; color: #8a5b08; }
    .status-bad, .pill.disconnected, .pill.failed { border-color: #f0c8cc; background: #fff3f4; color: #ad303c; }
    .notice { margin: 0 0 17px; padding: 13px 15px; border: 1px solid #f0dfb8; border-radius: 10px; background: #fff9eb; color: #79550e; }
    .notice.compact { padding: 10px 13px; font-size: 12px; }
    .ok { padding: 11px 14px; border: 1px solid #c8eadf; border-radius: 9px; background: #eefaf5; color: #08734f; }
    .bad { padding: 11px 14px; border: 1px solid #f0c8cc; border-radius: 9px; background: #fff3f4; color: #ad303c; overflow-wrap: anywhere; }
    .route-builder { display: grid; grid-template-columns: minmax(190px, .75fr) minmax(300px, 1.6fr); gap: 20px; align-items: start; }
    .destination-picker { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 9px; margin: 7px 0 15px; }
    .check-card { display: flex; align-items: flex-start; gap: 9px; margin: 0; padding: 11px; border: 1px solid var(--line); border-radius: 9px; background: var(--surface-soft); cursor: pointer; }
    .check-card input { margin-top: 3px; }
    .check-card strong { display: block; color: var(--ink); font-size: 12px; }
    .check-card small { display: block; margin-top: 2px; font-weight: 450; }
    .empty-state { padding: 26px 16px; border: 1px dashed #cbd6e5; border-radius: 10px; background: var(--surface-soft); color: var(--muted); text-align: center; }
    .footer { margin-top: 26px; padding-top: 16px; border-top: 1px solid var(--line); color: var(--muted); font-size: 11px; }
    @media (max-width: 950px) {
      .app-shell { grid-template-columns: minmax(0, 1fr); }
      .sidebar { position: static; height: auto; padding: 15px 16px 10px; }
      .sidebar-caption, .nav-label, .sidebar-bottom { display: none; }
      .nav-group { margin: 0; }
      .nav-group-label { display: none; }
      .main-nav { display: flex; width: 100%; max-width: 100%; gap: 5px; margin-top: 13px; overflow-x: auto; }
      .main-nav a { flex: 0 0 auto; min-height: 38px; padding: 6px 9px; white-space: nowrap; }
      .nav-icon { width: 30px; height: 30px; flex-basis: 30px; }
      .topbar { min-height: 52px; padding: 0 20px; }
      .page-content { padding: 24px 20px 34px; }
    }
    @media (max-width: 1200px) {
      .dashboard-metrics { grid-template-columns: repeat(3, minmax(0, 1fr)); }
    }
    @media (max-width: 620px) {
      .topbar-tag { display: none; }
      .page-content { padding: 20px 13px 28px; }
      .topbar { padding: 0 14px; }
      .panel { padding: 16px; border-radius: 11px; }
      .table { min-width: 620px; }
      .metric-card { min-height: 96px; padding: 15px; }
      .grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
      .metric { font-size: 25px; }
      .route-builder { grid-template-columns: 1fr; gap: 8px; }
      .destination-picker { grid-template-columns: 1fr; }
      .hero { display: block; padding: 20px 17px; }
      .hero-actions { margin-top: 16px; }
      .steps { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; }
      .step-card { padding: 12px; }
      .status-strip { grid-template-columns: 1fr; gap: 7px; }
      .status-item { padding: 9px 12px; }
      .dashboard-metrics { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
      .dashboard-metric { min-height: 150px; padding: 15px; border-radius: 19px; }
      .metric-icon { width: 40px; height: 40px; flex-basis: 40px; border-radius: 14px; }
      .dashboard-metric .metric { font-size: 31px; }
      .dashboard-panel { border-radius: 18px; }
      .section-nav { margin-right: -3px; margin-left: -3px; }
      .disclosure > summary { padding: 16px; }
      .disclosure-content { padding: 16px; }
    }
    @media (max-width: 380px) {
      .dashboard-metrics { grid-template-columns: 1fr; }
    }
    @media (max-width: 950px) {
      .steps { grid-template-columns: repeat(2, minmax(0, 1fr)); }
      .hero { align-items: center; }
    }
    .mobile-menu-btn { display: none; align-items: center; justify-content: center; width: 38px; height: 38px; border: 1px solid var(--line); border-radius: 10px; background: var(--surface); color: var(--ink); cursor: pointer; }
    .mobile-brand { display: none; align-items: center; gap: 8px; color: var(--ink); font-size: 16px; font-weight: 780; letter-spacing: -.3px; }
    .mobile-brand .brand-mark { width: 28px; height: 28px; border-radius: 8px; font-size: 13px; }
    .sidebar-close-btn { display: none; margin-left: auto; align-items: center; justify-content: center; width: 32px; height: 32px; border: 1px solid rgba(255,255,255,.15); border-radius: 8px; background: rgba(255,255,255,.06); color: #eef3ff; cursor: pointer; font-size: 18px; line-height: 1; }
    .sidebar-backdrop { display: none; position: fixed; inset: 0; background: rgba(16, 27, 50, .48); backdrop-filter: blur(2px); z-index: 40; }
    @media (max-width: 900px) {
      html, body { overflow-x: hidden; max-width: 100%; }
      .app-shell { grid-template-columns: 1fr; max-width: 100%; overflow-x: hidden; }
      .sidebar { position: fixed; top: 0; left: 0; bottom: 0; width: 272px; max-width: 85vw; height: 100dvh; overflow-y: auto; overflow-x: hidden; z-index: 50; transform: translateX(-100%); transition: transform .22s cubic-bezier(.4, 0, .2, 1); box-shadow: 12px 0 32px rgba(10, 18, 35, .28); }
      .sidebar * { max-width: 100%; }
      .main-nav { display: grid; grid-auto-flow: row; grid-template-columns: 1fr; overflow-x: visible; }
      .sidebar.is-open { transform: translateX(0); }
      .sidebar-backdrop.is-open { display: block; }
      .sidebar-close-btn { display: inline-flex; }
      .mobile-menu-btn { display: inline-flex; }
      .mobile-brand { display: inline-flex; }
      .topbar { position: sticky; top: 0; z-index: 30; min-height: 58px; padding: 0 16px; background: rgba(255,255,255,.94); backdrop-filter: blur(8px); }
      .topbar-kicker, .topbar-tag { display: none; }
      .page-content { padding: 18px 16px 32px; }
      .hero { flex-direction: column; padding: 20px; gap: 14px; }
      .dashboard-metrics, .steps, .status-strip { grid-template-columns: 1fr; }
      .table th, .table td { padding: 8px 6px; font-size: 12px; word-break: break-word; }
      .fb-config-form { flex-direction: column; align-items: stretch; }
      .fb-field, .fb-field.small { flex: 1 1 auto; }
    }
    @media (prefers-reduced-motion: reduce) {
      *, *:before, *:after { scroll-behavior: auto !important; transition-duration: .01ms !important; }
    }
  </style>
</head>
<body>
  <div class="sidebar-backdrop" id="sidebar-backdrop"></div>
  <div class="app-shell<?=$isLoggedIn ? '' : ' logged-out'?>">
    <aside class="sidebar" id="app-sidebar">
      <div style="display:flex;align-items:center;gap:8px;">
        <a class="brand" href="index.php"><span class="brand-mark">C</span><span class="brand-name">Channel<span>Bridge</span></span></a>
        <button type="button" class="sidebar-close-btn" id="sidebar-close-btn" aria-label="Close menu">&times;</button>
      </div>
      <div class="sidebar-caption">Content operations</div>
      <?php if ($isLoggedIn): ?>
        <?php foreach ($navigation as $group => $items): ?>
          <div class="nav-group">
            <div class="nav-label nav-group-label"><?=h($group)?></div>
            <nav class="main-nav" aria-label="<?=h($group)?>">
              <?php foreach ($items as [$label, $href, $icon]): ?>
                <a href="<?=h($href)?>" class="<?=$currentPage === $href ? 'active' : ''?><?=$href === 'whatsapp.php' ? ' whatsapp-link' : ''?>" <?=$currentPage === $href ? 'aria-current="page"' : ''?>>
                  <span class="nav-icon"><?=ui_icon_svg($icon)?></span><span><?=h($label)?></span>
                </a>
              <?php endforeach; ?>
            </nav>
          </div>
          <?php endforeach; ?>
        <div class="sidebar-bottom">ChannelBridge<br><a href="logout.php">Sign out</a></div>
      <?php endif; ?>
    </aside>
    <div class="main-area">
      <header class="topbar">
        <div style="display:flex;align-items:center;gap:12px;">
          <?php if ($isLoggedIn): ?>
            <button type="button" class="mobile-menu-btn" id="mobile-menu-btn" aria-label="Open menu">
              <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
            </button>
          <?php endif; ?>
          <a class="mobile-brand" href="index.php"><span class="brand-mark">C</span><span>ChannelBridge</span></a>
          <div class="topbar-kicker">Operations workspace</div>
        </div>
        <div class="topbar-tag"><span class="topbar-dot"></span> WhatsApp-first workspace</div>
      </header>
      <script>
        (function () {
          var btn = document.getElementById('mobile-menu-btn');
          var closeBtn = document.getElementById('sidebar-close-btn');
          var sidebar = document.getElementById('app-sidebar');
          var backdrop = document.getElementById('sidebar-backdrop');
          if (!btn || !sidebar || !backdrop) return;
          function toggle(open) {
            sidebar.classList.toggle('is-open', open);
            backdrop.classList.toggle('is-open', open);
          }
          btn.addEventListener('click', function () { toggle(!sidebar.classList.contains('is-open')); });
          if (closeBtn) closeBtn.addEventListener('click', function () { toggle(false); });
          backdrop.addEventListener('click', function () { toggle(false); });
          document.addEventListener('keydown', function (e) { if (e.key === 'Escape') toggle(false); });
        })();
      </script>
      <main class="page-content">
<?php
}

function render_fb_posts_section(PDO $pdo, int $limit = 10): void {
    $posts = [];
    $error = null;
    try {
        $stmt = $pdo->prepare(
            'SELECT id, post_id, page_url, author_name, content_text, post_url, image_url, published_at, is_seed, scraped_at
             FROM fb_posts
             WHERE is_seed = 0
             ORDER BY id DESC
             LIMIT ?'
        );
        $stmt->bindValue(1, max(1, min(50, $limit)), PDO::PARAM_INT);
        $stmt->execute();
        $posts = $stmt->fetchAll();
    } catch (Throwable $e) {
        $error = 'Facebook posts table is not available yet. Run database_upgrade.sql.';
    }

    $rootDir = dirname(__DIR__);
    $connectorDir = $rootDir . DIRECTORY_SEPARATOR . 'facebook-connector';
    $envFile = $connectorDir . DIRECTORY_SEPARATOR . '.env';
    $stateFile = $connectorDir . DIRECTORY_SEPARATOR . 'fb-state.json';
    $pidFile = $connectorDir . DIRECTORY_SEPARATOR . 'connector.pid';

    $fbPageUrl = 'https://www.facebook.com/facebook';
    $pollSeconds = '120';
    if (is_file($envFile)) {
        foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            if (str_starts_with($line, 'FB_PAGE_URL=')) {
                $fbPageUrl = trim(substr($line, strlen('FB_PAGE_URL=')));
            } elseif (str_starts_with($line, 'POLL_SECONDS=')) {
                $pollSeconds = trim(substr($line, strlen('POLL_SECONDS=')));
            }
        }
    }

    $hasSession = is_file($stateFile);
    $isRunning = is_file($pidFile) && trim((string)file_get_contents($pidFile)) !== '';
    $flash = $_SESSION['fb_flash'] ?? null;
    unset($_SESSION['fb_flash']);

    $destinations = $pdo->query(
        "SELECT id, name FROM destinations WHERE destination_type='whatsapp_channel' AND enabled=1 ORDER BY name"
    )->fetchAll();
    $watchedPages = $pdo->query(
        "SELECT s.id, s.name, s.external_id AS page_url, d.name AS destination_name
         FROM sources s
         LEFT JOIN source_destination_routes r ON r.source_id = s.id AND r.enabled = 1
         LEFT JOIN destinations d ON d.id = r.destination_id
         WHERE s.source_type = 'facebook_page' AND s.enabled = 1
         ORDER BY s.id DESC"
    )->fetchAll();

    $aiRows = $pdo->query(
        "SELECT setting_key, setting_value FROM settings WHERE setting_key IN ('ai_dedupe_enabled', 'ai_gemini_keys')"
    )->fetchAll(PDO::FETCH_KEY_PAIR);
    $aiEnabled = ($aiRows['ai_dedupe_enabled'] ?? '0') === '1';
    $aiKeys = (string)($aiRows['ai_gemini_keys'] ?? '');
    ?>
<style>
  .fb-controls { display: grid; gap: 12px; margin: 14px 0 18px; padding: 14px; border: 1px solid var(--line); border-radius: 12px; background: var(--surface-soft); }
  .fb-status-row { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px; }
  .fb-badges { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
  .fb-actions { display: flex; flex-wrap: wrap; gap: 8px; }
  .fb-config-form { display: flex; flex-wrap: wrap; gap: 10px; align-items: flex-end; }
  .fb-field { display: grid; gap: 4px; flex: 1 1 240px; }
  .fb-field.small { flex: 0 0 140px; }
  .fb-field label { font-size: 12px; font-weight: 600; color: var(--muted); }
  .fb-field input { padding: 8px 10px; border: 1px solid var(--line); border-radius: 8px; background: var(--surface); color: var(--ink); }
  .fb-flash { padding: 10px 12px; border-radius: 8px; border: 1px solid var(--line); background: var(--surface); color: var(--ink); font-size: 13px; }
  .fb-posts-grid { display: grid; gap: 12px; margin-top: 12px; }
  .fb-post-card { padding: 14px 16px; border: 1px solid var(--line); border-radius: 12px; background: var(--surface-soft); }
  .fb-post-head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px; margin-bottom: 8px; }
  .fb-post-author { font-weight: 700; color: var(--ink); }
  .fb-post-meta { color: var(--muted); font-size: 12px; }
  .fb-post-body { margin: 0 0 10px; white-space: pre-wrap; color: var(--ink); }
  .fb-post-img { display: block; max-width: 260px; max-height: 180px; border-radius: 8px; object-fit: cover; margin-bottom: 8px; border: 1px solid var(--line); }
  .fb-post-foot { display: flex; align-items: center; justify-content: space-between; gap: 10px; font-size: 12px; color: var(--muted); }
</style>
<section class="panel dashboard-panel" aria-label="Facebook Page posts">
  <div class="top">
    <div>
      <h2>Facebook Page watcher</h2>
      <p class="muted">Latest posts scraped from your configured public Facebook Page.</p>
    </div>
    <a class="btn" href="api/fb-posts.php" target="_blank" rel="noopener">View JSON</a>
  </div>

  <div class="fb-controls">
    <?php if ($flash !== null): ?>
      <div class="fb-flash"><?=h($flash)?></div>
    <?php endif; ?>

    <div class="fb-status-row">
      <div class="fb-badges">
        <span class="status <?=$isRunning ? 'status-good' : 'status-warn'?>"><?=$isRunning ? 'Worker running' : 'Worker stopped'?></span>
        <span class="status <?=$hasSession ? 'status-good' : 'status-warn'?>"><?=$hasSession ? 'Session saved' : 'Login required (run login-facebook.bat)'?></span>
      </div>
      <div class="fb-actions">
        <form method="post" action="api/fb-control.php" style="margin:0">
          <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
          <input type="hidden" name="action" value="start">
          <button class="btn primary" type="submit">Start watcher</button>
        </form>
        <form method="post" action="api/fb-control.php" style="margin:0">
          <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
          <input type="hidden" name="action" value="stop">
          <button class="btn" type="submit">Stop watcher</button>
        </form>
        <form method="post" action="api/fb-control.php" style="margin:0" onsubmit="return confirm('Clear all fetched Facebook posts?');">
          <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
          <input type="hidden" name="action" value="clear">
          <button class="btn" type="submit">Clear fetched</button>
        </form>
      </div>
    </div>

    <form class="fb-config-form" method="post" action="api/fb-control.php">
      <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
      <input type="hidden" name="action" value="add_page">
      <div class="fb-field" style="flex:0 0 180px;">
        <label for="fb_page_name">Page label</label>
        <input id="fb_page_name" name="fb_page_name" type="text" placeholder="e.g. Fabrizio Romano">
      </div>
      <div class="fb-field">
        <label for="fb_page_url">Facebook Page URL</label>
        <input id="fb_page_url" name="fb_page_url" type="url" required placeholder="https://www.facebook.com/...">
      </div>
      <div class="fb-field">
        <label for="destination_id">Post to WhatsApp channel</label>
        <select id="destination_id" name="destination_id" style="padding:8px 10px;border:1px solid var(--line);border-radius:8px;background:var(--surface);color:var(--ink);">
          <option value="0">-- Select destination --</option>
          <?php foreach ($destinations as $dest): ?>
            <option value="<?=h((string)$dest['id'])?>"><?=h($dest['name'])?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <button class="btn primary" type="submit">Add Page</button>
    </form>

    <?php if ($watchedPages): ?>
      <table class="table" style="margin-top:8px;">
        <thead>
          <tr><th>Page</th><th>URL</th><th>WhatsApp Destination</th><th style="text-align:right;">Action</th></tr>
        </thead>
        <tbody>
          <?php foreach ($watchedPages as $wp): ?>
            <tr>
              <td><strong><?=h($wp['name'])?></strong></td>
              <td><a href="<?=h($wp['page_url'])?>" target="_blank" rel="noopener"><?=h($wp['page_url'])?></a></td>
              <td><?=h($wp['destination_name'] ?: 'Not routed')?></td>
              <td style="text-align:right;">
                <form method="post" action="api/fb-control.php" style="margin:0;display:inline;" onsubmit="return confirm('Remove this Facebook Page?');">
                  <input type="hidden" name="csrf" value="<?=h(csrf_token())?>">
                  <input type="hidden" name="action" value="remove_page">
                  <input type="hidden" name="source_id" value="<?=h((string)$wp['id'])?>">
                  <button class="btn" type="submit">Remove</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    <?php else: ?>
      <div class="empty-state">No Facebook Pages added yet. Add one above to start watching.</div>
    <?php endif; ?>

  </div>
  <?php if ($error !== null): ?>
    <p class="muted"><?=h($error)?></p>
  <?php else: ?>
    <div id="fb-posts-container">
      <?php if (!$posts): ?>
        <div class="empty-state">No new Facebook posts yet. Waiting for new posts...</div>
      <?php else: ?>
        <div class="fb-posts-grid">
          <?php foreach ($posts as $post): ?>
            <article class="fb-post-card">
              <div class="fb-post-head">
                <span class="fb-post-author"><?=h($post['author_name'] ?: 'Facebook Page')?></span>
                <span class="fb-post-meta"><?=h($post['published_at'] ?: $post['scraped_at'])?></span>
              </div>
              <?php if (!empty($post['content_text'])): ?>
                <p class="fb-post-body"><?=h(mb_strimwidth((string)$post['content_text'], 0, 400, '…'))?></p>
              <?php endif; ?>
              <?php if (!empty($post['image_url'])): ?>
                <img class="fb-post-img" src="<?=h($post['image_url'])?>" alt="Facebook post attachment" loading="lazy">
              <?php endif; ?>
              <div class="fb-post-foot">
                <span>ID: <?=h($post['post_id'])?></span>
                <?php if (!empty($post['post_url'])): ?>
                  <a href="<?=h($post['post_url'])?>" target="_blank" rel="noopener">Open post</a>
                <?php endif; ?>
              </div>
            </article>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
    <script>
      (function () {
        const container = document.getElementById('fb-posts-container');
        if (!container) return;

        function esc(str) {
          return String(str ?? '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
        }

        async function refreshPosts() {
          try {
            const res = await fetch('api/fb-posts.php?limit=20', { cache: 'no-store' });
            if (!res.ok) return;
            const data = await res.json();
            if (!data.ok || !Array.isArray(data.posts)) return;

            if (data.posts.length === 0) {
              container.innerHTML = '<div class="empty-state">No new Facebook posts yet. Waiting for new posts...</div>';
              return;
            }

            const cards = data.posts.map((post) => {
              const text = post.content_text ? `<p class="fb-post-body">${esc(post.content_text.slice(0, 400))}</p>` : '';
              const img = post.image_url ? `<img class="fb-post-img" src="${esc(post.image_url)}" alt="Facebook post attachment" loading="lazy">` : '';
              return `
                <article class="fb-post-card">
                  <div class="fb-post-head">
                    <span class="fb-post-author">Facebook Page</span>
                    <span class="fb-post-meta">${esc(post.scraped_at || '')}</span>
                  </div>
                  ${text}
                  ${img}
                  <div class="fb-post-foot">
                    <span>ID: ${esc(post.post_id)}</span>
                  </div>
                </article>
              `;
            }).join('');

            container.innerHTML = `<div class="fb-posts-grid">${cards}</div>`;
          } catch (_) {
            // ignore transient network errors
          }
        }

        setInterval(refreshPosts, 10000);
      })();
    </script>
  <?php endif; ?>
</section>
<?php
}

function page_footer(): void { ?>
        <footer class="footer">ChannelBridge · Private content routing workspace · Keep account tokens and sessions secure.</footer>
      </main>
    </div>
  </div>
</body>
</html>
<?php }
