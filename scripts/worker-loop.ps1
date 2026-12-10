$PhpPath = 'C:\xampp\php\php.exe'
$ProjectRoot = 'C:\xampp\htdocs\Maintaintrack'

$Workers = @(
    @{ Script = 'scripts\publish_central_outbox.php'; Arguments = @('20') },
    @{ Script = 'scripts\maintain_integration_worker.php'; Arguments = @('--once') }
)

while ($true) {
    foreach ($Worker in $Workers) {
        $ScriptPath = Join-Path $ProjectRoot $Worker.Script
        $WorkerArgs = $Worker.Arguments

        if (-not (Test-Path $ScriptPath)) {
            Write-Warning "Worker script not found: $ScriptPath"
            continue
        }

        Write-Host "[$(Get-Date -Format 'HH:mm:ss')] Running (Worker.Script)"
        Push-Location $ProjectRoot
        try {
            & $PhpPath $ScriptPath @WorkerArgs
            if ($LASTEXITCODE -ne 0) {
                Write-Warning "Worker exited with code $LASTEXITCODE"
            }
        }
        catch {
            Write-Warning $_
        }
        finally {
            Pop-Location
        }
    }

    Start-Sleep -Seconds 5
}


