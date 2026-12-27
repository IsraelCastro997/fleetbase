param([Parameter(Mandatory=$true)][string]$Image)

$ErrorActionPreference = 'Stop'
[Console]::OutputEncoding = New-Object System.Text.UTF8Encoding($false)
Add-Type -AssemblyName System.Runtime.WindowsRuntime
$storageFile = [Windows.Storage.StorageFile,Windows.Storage,ContentType=WindowsRuntime]
$streamType = [Windows.Storage.Streams.IRandomAccessStream,Windows.Storage.Streams,ContentType=WindowsRuntime]
$decoderType = [Windows.Graphics.Imaging.BitmapDecoder,Windows.Graphics.Imaging,ContentType=WindowsRuntime]
$bitmapType = [Windows.Graphics.Imaging.SoftwareBitmap,Windows.Graphics.Imaging,ContentType=WindowsRuntime]
$ocrEngine = [Windows.Media.Ocr.OcrEngine,Windows.Foundation,ContentType=WindowsRuntime]
$ocrResult = [Windows.Media.Ocr.OcrResult,Windows.Foundation,ContentType=WindowsRuntime]
$language = [Windows.Globalization.Language,Windows.Globalization,ContentType=WindowsRuntime]
$fileAccess = [Windows.Storage.FileAccessMode,Windows.Storage,ContentType=WindowsRuntime]
$asTask = [System.WindowsRuntimeSystemExtensions].GetMethods() | Where-Object {
    $_.Name -eq 'AsTask' -and $_.IsGenericMethod -and $_.GetParameters().Count -eq 1 -and
    $_.GetParameters()[0].ParameterType.Name -eq 'IAsyncOperation`1'
} | Select-Object -First 1

function Wait-Result($Operation, [type]$ResultType) {
    $task = $asTask.MakeGenericMethod($ResultType).Invoke($null, @($Operation))
    $task.GetAwaiter().GetResult()
}

$file = Wait-Result ($storageFile::GetFileFromPathAsync($Image)) $storageFile
$stream = Wait-Result ($file.OpenAsync($fileAccess::Read)) $streamType
try {
    $decoder = Wait-Result ($decoderType::CreateAsync($stream)) $decoderType
    $bitmap = Wait-Result ($decoder.GetSoftwareBitmapAsync()) $bitmapType
    try {
        $engine = $ocrEngine::TryCreateFromLanguage((New-Object $language.FullName -ArgumentList 'es-MX'))
        if (!$engine) { $engine = $ocrEngine::TryCreateFromUserProfileLanguages() }
        if (!$engine) { throw 'OCR language unavailable' }
        $result = Wait-Result ($engine.RecognizeAsync($bitmap)) $ocrResult
        @($result.Lines | ForEach-Object { $_.Text }) -join "`n"
    } finally { $bitmap.Dispose() }
} finally { $stream.Dispose() }
