<!DOCTYPE html>
<html lang="id">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8">
    <title>{{ $slip['filename'] }}</title>
    <style>
        @page { size: A4 portrait; margin: 5mm 9mm; }
        body { margin: 0; background: #fff; }
    </style>
</head>
<body>
    @include('payroll.partials.slip-document', [
        'slip' => $slip,
        'logoSource' => public_path('images/annur_logo2.png'),
    ])
</body>
</html>
