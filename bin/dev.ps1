# PowerShell twin of bin/dev. Usage: .\bin\dev.ps1 artisan migrate
param([Parameter(Position = 0)][string]$Cmd = 'sh', [Parameter(ValueFromRemainingArguments = $true)][string[]]$Rest)
Set-Location (Join-Path $PSScriptRoot '..')
switch ($Cmd) {
    'artisan'  { docker compose exec app php artisan @Rest }
    'composer' { docker compose exec app composer @Rest }
    'test'     { docker compose exec app php artisan test @Rest }
    'php'      { docker compose exec app php @Rest }
    { $_ -in 'pnpm', 'npm', 'npx', 'vp' } { docker compose exec app $Cmd @Rest }
    'sh'       { docker compose exec app bash }
    default    { docker compose exec app $Cmd @Rest }
}
