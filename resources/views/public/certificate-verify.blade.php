<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow, noarchive">
<title>Certificate verification</title>
<style>
body{margin:0;font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:#f3f5f9;color:#14213d;display:flex;min-height:100vh;align-items:center;justify-content:center;padding:16px}
.card{background:#fff;border-radius:16px;box-shadow:0 6px 30px rgba(20,33,61,.12);max-width:480px;width:100%;padding:28px}
.logo{max-height:64px;display:block;margin:0 auto 8px}
h1{font-size:18px;text-align:center;margin:0 0 16px}
.badge{display:block;text-align:center;font-weight:700;border-radius:999px;padding:8px 14px;margin:0 auto 18px;width:fit-content}
.valid{background:#e3f6ea;color:#14663a}.revoked{background:#fde8e8;color:#9b1c1c}.superseded{background:#fff4d6;color:#7a5200}.not_found{background:#eceff4;color:#394150}
dl{margin:0}dt{font-size:12px;text-transform:uppercase;letter-spacing:.04em;color:#68728a;margin-top:12px}dd{margin:2px 0 0;font-size:16px;font-weight:600}
p.note{font-size:13px;color:#68728a;text-align:center;margin:18px 0 0}
</style>
</head>
<body>
<main class="card">
@if($logo)<img class="logo" src="{{ $logo }}" alt="">@endif
@if($d['status'] === 'not_found')
<h1>Certificate verification</h1>
<span class="badge not_found">Certificate not found</span>
<p class="note">This verification link is not valid. Check the QR code or ask the institute.</p>
@else
<h1>{{ $d['institute'] }}</h1>
<span class="badge {{ $d['status'] }}">@if($d['status']==='valid')Valid certificate @elseif($d['status']==='revoked')Revoked @else Superseded by a newer certificate @endif</span>
<dl>
<dt>Verification number</dt><dd>{{ $d['code'] }}</dd>
<dt>Student name</dt><dd>{{ $d['name'] }}</dd>
<dt>Course</dt><dd>{{ $d['course'] }}</dd>
<dt>Duration</dt><dd>{{ $d['duration'] }}</dd>
<dt>Issue date</dt><dd>{{ $d['issue_date'] }}</dd>
</dl>
@endif
</main>
</body>
</html>
