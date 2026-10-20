$ErrorActionPreference = 'Stop'
$repoRoot = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
$suffix = [Guid]::NewGuid().ToString('N').Substring(0, 12)
$container = "n1rota-legal-test-$suffix"
$volume = "n1rota-legal-test-$suffix"
$image = 'n1rota-legal-test:local'

function Invoke-Docker {
    param([Parameter(ValueFromRemainingArguments = $true)][string[]] $Arguments)
    & docker @Arguments
    if ($LASTEXITCODE -ne 0) { throw "Docker falhou: $($Arguments[0])" }
}

function Start-Fixture {
    Invoke-Docker run --detach --name $container --network host --env N1ROTA_LEGAL_ROLL_SIZE=1MiB `
        --volume "${repoRoot}/deploy/tests/legal-access/Caddyfile:/etc/caddy/Caddyfile:ro" `
        --volume "${repoRoot}/deploy/vps/legal-access.caddy:/etc/caddy/legal-access.caddy:ro" `
        --volume "${volume}:/var/log/n1rota-legal" caddy:2.8.4-alpine | Out-Null
    Start-Sleep -Seconds 2
}

function Run-Client([string] $Mode) {
    Invoke-Docker run --rm --user 0 --network host --volume "${repoRoot}/deploy:/deploy:ro" `
        --volume "${volume}:/legal" $image python /deploy/tests/legal-access/test_caddy.py $Mode
}

try {
    Invoke-Docker build --quiet --tag $image "$repoRoot/deploy/tests/legal-access" | Out-Null
    Invoke-Docker run --rm --user 0 --network none --volume "${repoRoot}/deploy:/deploy:ro" `
        $image python /deploy/tests/legal-access/test_store.py
    Invoke-Docker volume create $volume | Out-Null
    Invoke-Docker run --rm --network none --volume "${volume}:/legal" alpine:3.22 chmod 700 /legal
    Start-Fixture
    Run-Client capture
    Run-Client rotation
    Invoke-Docker restart $container | Out-Null
    Start-Sleep -Seconds 2
    Run-Client persistence
    Invoke-Docker rm -f $container | Out-Null
    Start-Fixture
    Run-Client persistence
    Invoke-Docker exec $container caddy reload --force --config /etc/caddy/Caddyfile --adapter caddyfile | Out-Null
    Run-Client persistence
    # UID alheio não pode nem listar o diretório.
    Invoke-Docker run --rm --user 65534:65534 --network none --volume "${volume}:/legal:ro" `
        alpine:3.22 sh -c 'if ls /legal >/dev/null 2>&1; then exit 1; else exit 0; fi'
    Write-Output 'PASS: unauthorized UID denied'
    Invoke-Docker exec --user 65534:65534 $container sh -c `
        'if caddy reload --config /etc/caddy/Caddyfile --adapter caddyfile >/dev/null 2>&1; then exit 1; else exit 0; fi'
    Write-Output 'PASS: unauthorized Caddy admin socket denied'
    Run-Client sizing
} catch {
    & docker logs --tail 15 $container
    throw
} finally {
    $ErrorActionPreference = 'Continue'
    & docker rm -f $container 2>$null | Out-Null
    & docker volume rm $volume 2>$null | Out-Null
}
