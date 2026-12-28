{{-- Core self-contained recovery layout: no theme, no Filament, no Livewire, no external assets. --}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>TN CMS recovery</title>
    <style>
        body { font-family: system-ui, sans-serif; max-width: 46rem; margin: 3rem auto; padding: 0 1rem; color: #1f2937; }
        table { border-collapse: collapse; width: 100%; margin: 1rem 0; }
        td, th { border: 1px solid #d1d5db; padding: .4rem .6rem; text-align: left; }
        form.inline { display: inline; }
        label { display: block; margin: .6rem 0 .2rem; }
        input[type=text], input[type=email], input[type=password] { width: 100%; padding: .4rem; }
        .note { background: #fef3c7; padding: .6rem; }
    </style>
</head>
<body>
    <h1>TN CMS recovery</h1>
    @yield('content')
</body>
</html>
