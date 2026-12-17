$ErrorActionPreference = 'Stop'
$base = 'http://127.0.0.1:11434'
$php = Join-Path $PSScriptRoot 'vendor\php84\php.exe'
if (!(Test-Path -LiteralPath $php)) {
    $php = (Get-Command php.exe).Source
}

Push-Location $PSScriptRoot
try {
    # Read only model settings from the same configuration Laravel uses.
    $settings = @'
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
echo json_encode(config('tarot.ollama'));
'@ | & $php -d display_errors=stderr
    if ($LASTEXITCODE -ne 0) { throw 'Laravel configuration unavailable.' }
    $config = $settings | ConvertFrom-Json
    try {
        $null = Invoke-RestMethod "$base/api/version" -TimeoutSec 3
    } catch {
        $exe = Join-Path $env:LOCALAPPDATA 'Programs\Ollama\ollama.exe'
        if (!(Test-Path -LiteralPath $exe)) {
            $exe = (Get-Command ollama.exe).Source
        }
        $previousHost = $env:OLLAMA_HOST
        try {
            $env:OLLAMA_HOST = '127.0.0.1:11434'
            Start-Process -FilePath $exe -ArgumentList 'serve' -WindowStyle Hidden
        } finally {
            $env:OLLAMA_HOST = $previousHost
        }
        for ($i = 0; $i -lt 15; $i++) {
            Start-Sleep -Seconds 1
            try {
                $null = Invoke-RestMethod "$base/api/version" -TimeoutSec 2
                break
            } catch {
                if ($i -eq 14) { throw }
            }
        }
    }

    $body = @{
        model = $config.model
        stream = $false
        keep_alive = '20m'
        options = @{ num_ctx = 1024; num_gpu = $config.gpu_layers; num_thread = 6 }
    } | ConvertTo-Json
    $result = Invoke-RestMethod "$base/api/generate" -Method Post -ContentType 'application/json' -Body $body -TimeoutSec 120
    if (!$result.done) { throw 'Model did not finish loading.' }
    Write-Output "Ready: $($result.model)"
} finally {
    Pop-Location
}
