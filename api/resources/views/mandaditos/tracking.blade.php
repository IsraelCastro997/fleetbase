<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta http-equiv="refresh" content="15">
    <meta name="referrer" content="no-referrer">
    <title>Seguimiento Mandaditos</title>
</head>
<body>
    <h1>Tu pedido va en camino</h1>
    <p>Folio {{ $folio }}</p>
    @if ($latitude !== null && $longitude !== null)
        <iframe title="Ubicación del repartidor" width="100%" height="450" referrerpolicy="no-referrer"
            src="https://www.openstreetmap.org/export/embed.html?bbox={{ $longitude - 0.01 }},{{ $latitude - 0.01 }},{{ $longitude + 0.01 }},{{ $latitude + 0.01 }}&amp;layer=mapnik&amp;marker={{ $latitude }},{{ $longitude }}"></iframe>
    @else
        <p>Esperando la ubicación del repartidor.</p>
    @endif
    <p>La ubicación se actualiza cada 15 segundos mientras tu pedido va en camino.</p>
</body>
</html>
