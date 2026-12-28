<x-layout title="Payroll">
<style>
#pr {--ink:#182536;--accent:#09695f;--muted:#566678;--line:#dce3e8;color:var(--ink);font-size:14px;font-variant-numeric:tabular-nums}
#pr :is(.bar,.actions){display:flex;align-items:center;gap:12px;flex-wrap:wrap}
#pr .bar{justify-content:space-between}
#pr h1{font-size:26px;letter-spacing:-.8px;font-weight:700}
#pr h2{font-size:17px;font-weight:650}
#pr :is(p,small){display:block;color:var(--muted);line-height:1.6}
#pr .box,#pr dialog{background:white;border:1px solid var(--line);border-radius:13px;padding:20px;margin-top:18px}
#pr .gridx{display:grid;gap:14px;grid-template-columns:repeat(auto-fit,minmax(min(100%,170px),1fr));margin:16px 0}
#pr .stat{padding:17px 19px;border:1px solid var(--line);background:white;border-radius:12px}
#pr .stat b{font-size:22px;display:block;letter-spacing:-.6px}
#pr button,#pr .link{cursor:pointer;background:white;border:1px solid #cdd7df;border-radius:8px;font-weight:600;padding:8px 13px;font-size:13px;white-space:nowrap}
#pr button:hover,#pr .link:hover{background:#eef6f5;color:var(--accent)}
#pr button.primary{background:var(--accent);color:white;border-color:var(--accent)}
#pr button:disabled{opacity:.45;cursor:default}
#pr nav{display:flex;overflow:auto;border-bottom:1px solid var(--line);margin:18px 0}
#pr nav button{border:0;border-bottom:3px solid transparent;background:none;border-radius:0;color:var(--muted);padding:12px 16px}
#pr nav button[aria-selected=true]{color:var(--accent);border-color:var(--accent)}
#pr .scroll{overflow:auto;margin-top:14px}
#pr table{width:100%;border-collapse:collapse;text-align:left;white-space:nowrap;font-size:13px}
#pr th{background:#f3f6f8;color:var(--muted);font-weight:600}
#pr :is(th,td){padding:11px 10px;border-bottom:1px solid var(--line);vertical-align:middle}
#pr td.num{text-align:right}
#pr .tag{display:inline-block;background:#e6f6ef;color:#136349;border-radius:20px;padding:3px 9px;font-size:12px;font-weight:600}
#pr .warn{background:#fff3d9;color:#914608}
#pr label{display:grid;gap:5px;color:#405066;font-weight:550;font-size:13px}
#pr :is(input,select){padding:9px 10px;border-radius:7px;border:1px solid #cbd5df;background:white;font-size:14px;font-weight:400;min-width:0;width:100%;color:var(--ink)}
#pr td input{min-width:105px}
#pr dialog{position:fixed;inset:0;margin:auto;width:min(820px,96vw);max-height:91vh;color:inherit;box-shadow:0 18px 60px #101b2929}
#pr dialog::backdrop{background:#101b2977}
#pr .foot{position:sticky;bottom:-20px;padding:16px 0;background:white;border-top:1px solid var(--line);margin-top:18px}
#pr details{padding:12px 0;border-top:1px solid var(--line);margin-top:14px}
#pr summary{cursor:pointer;font-weight:600}
#pr [role=alert]:not(:empty){padding:12px;background:#fef0e9;color:#983019;border-radius:8px;margin:12px 0}
#pr .blank{text-align:center;padding:32px 0}
#pr .blank p{margin:6px 0 16px}
#pr .item{display:flex;align-items:end;gap:8px;margin:9px 0;flex-wrap:wrap}
#pr .item label{flex:1;min-width:105px}
#pr [hidden]{display:none}
</style>
<section id="pr" data-url="{{ route('payroll.index', [], false) }}" data-token="{{ csrf_token() }}" data-date="{{ now('Asia/Manila')->toDateString() }}">
    <div class="bar"><div><h1>Payroll</h1><p>{{ app(\App\Domain\Tenancy\Tenancy::class)->tenant()->name }} · Government payroll · PHP</p></div>
    <div class="actions">
        @if (app(\App\Domain\Tenancy\ModeGate::class)->standalone())
            <a class="link" href="{{ route('dtr.index') }}">Daily time records</a>
        @endif
        <button data-do="new" class="primary">New pay run</button>
    </div></div>
    <nav aria-label="Payroll sections"></nav>
    <div role="alert"></div><div id="pr-status" role="status">Loading payroll…</div>
    <div id="pr-content"></div>
    <dialog aria-labelledby="pr-title"><div class="bar"><h2 id="pr-title"></h2><button data-do="cancel" aria-label="Close">Close</button></div><div role="alert"></div><form id="pr-form"></form></dialog>
</section>
<script>{!! file_get_contents(base_path('payroll engine/resources/js/management.js')) !!}</script>
</x-layout>
