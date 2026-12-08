[CmdletBinding()]
param([string]$OutputDirectory)

# Preview by default. This script never connects to hosting or to a database.
$ErrorActionPreference = 'Stop'
$projectRoot = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '../..')).Path
$selection = [Collections.Generic.List[object]]::new()

function Get-ProjectItem([string]$RelativePath) {
    $path = [IO.Path]::GetFullPath((Join-Path $projectRoot $RelativePath))
    if (-not $path.StartsWith($projectRoot + [IO.Path]::DirectorySeparatorChar, [StringComparison]::OrdinalIgnoreCase)) {
        throw "Path outside project: $RelativePath"
    }
    $item = Get-Item -LiteralPath $path -Force
    $ancestor = $item
    while ($ancestor.FullName -ne $projectRoot) {
        if ($ancestor.Attributes -band [IO.FileAttributes]::ReparsePoint) { throw "Linked path: $RelativePath" }
        $ancestor = Get-Item -LiteralPath (Split-Path -Parent $ancestor.FullName) -Force
    }
    return $item
}

function Add-SelectedFile([string]$Source, [string]$Destination) {
    $item = Get-ProjectItem $Source
    if ($item.PSIsContainer) { throw "Expected a file: $Source" }
    if ($Destination -match '(^|/)\.\.(/|$)|^[/\\]|:') { throw 'Invalid destination' }
    $selection.Add([pscustomobject]@{Source=$Source; Destination=$Destination; Bytes=$item.Length})
}

function Get-DirectoryFiles([string]$RelativePath) {
    $pending = [Collections.Generic.Stack[object]]::new()
    $pending.Push((Get-ProjectItem $RelativePath))
    while ($pending.Count) {
        $item = $pending.Pop()
        if ($item.Attributes -band [IO.FileAttributes]::ReparsePoint) { throw "Linked path: $($item.FullName)" }
        if ($item.PSIsContainer) {
            foreach ($child in (Get-ChildItem -LiteralPath $item.FullName -Force)) { $pending.Push($child) }
        } else {
            $item.FullName.Substring($projectRoot.Length + 1).Replace('\', '/')
        }
    }
}

# Exact local-only root files. No broad '*test*' or '*diagnostic*' exclusions.
$localRoot = @(
    'bd.php', 'bd.example.php', 'router.php',
    'assistant-test.php', 'assistant-setup.php', 'telegram-chat-ids.php',
    'telegram-test-notification.php', 'telegram-support-test.php',
    'contact-alien.js', 'contact-alien-cursor.js', 'contact-alien-live.js',
    'contact-alien-v2.js', 'contact-alien-video.js'
)
$runtimeRoot = @(
    '404.php', 'analytics.php', 'app.php', 'cart.php', 'consent.php', 'cookies.php',
    'create-order.php', 'home.php', 'index.php', 'layout.php', 'migrate.php',
    'personal-data-maintenance.php', 'privacy.php', 'tariffs.php',
    'telegram-poll.php', 'telegram-webhook.php', 'telegram-worker.php',
    'analytics-consent.js', 'animation-runtime.js', 'cart-store.js', 'cms-picker.js',
    'contact-alien-idle.js', 'contact-wizard.js', 'cursor-stars.js',
    'mobile-navigation.js', 'planet-panels.js', 'projects-carousel.js',
    'service-select.js', 'sphere-code-loop.js', 'tariffs-mobile.js', 'technology-stack.js', 'web-chat.js',
    'analytics-consent.css', 'cart-mobile.css', 'checkout-mobile.css', 'contact-desktop.css',
    'error-page.css', 'home-services.css', 'landing-offer.css', 'styles.css',
    'tariff-cart.css', 'tariffs-mobile.css'
)
foreach ($item in (Get-ChildItem -LiteralPath $projectRoot -File -Force)) {
    if ($item.Extension -in @('.php', '.css', '.js') -and $item.Name -notin $runtimeRoot -and $item.Name -notin $localRoot) {
        throw "Unreviewed root source file; update the selection explicitly: $($item.Name)"
    }
}
foreach ($relative in $runtimeRoot) { Add-SelectedFile $relative ('public_html/' + $relative) }
# Local credentials are never read or copied. Use the safe connector template instead.
Add-SelectedFile 'bd.example.php' 'public_html/bd.php'

$localResources = @(
    'assets/images/contact-alien-kling-reference.png',
    'assets/alien/ring-seam-preview.jpg',
    'assets/alien/cursor-video/generation-reference-green.png',
    'assets/alien/tariffs/reference-green.png',
    'assets/images/tariffs/landing-devices.png',
    'assets/images/tariffs/landing-devices-v2.png',
    'assets/images/tariffs/shop-devices.png'
)
$assetExtensions = @('.css','.js','.json','.png','.jpg','.jpeg','.webp','.avif','.gif','.svg','.ico','.woff','.woff2','.ttf','.otf','.mp4','.webm','.txt')
foreach ($directory in @('admin','api','assets','components','partials','portfolio','services','migrations')) {
    foreach ($relative in (Get-DirectoryFiles $directory)) {
        if ($relative -in $localResources -or $relative -match '^assets/images/tariffs/[^/]+-source\.md$' -or $relative.EndsWith('/.gitkeep')) { continue }
        if ($directory -eq 'migrations') {
            if ([IO.Path]::GetFileName($relative) -eq '20260907_assistant.sql') { continue }
            if ($relative -notmatch '^migrations/[0-9]{3}_[^/]+\.sql$') { throw "Unreviewed migration: $relative" }
        } elseif ($directory -in @('assets','portfolio')) {
            $allowed = $assetExtensions + @('.html')
            if ([IO.Path]::GetExtension($relative).ToLowerInvariant() -notin $allowed) { throw "Unreviewed public resource: $relative" }
            if ($relative -match '(^|/)\.' -or $relative -match '\.(log|bak|zip|env|sql)$') { throw "Non-public resource: $relative" }
        } elseif ([IO.Path]::GetExtension($relative).ToLowerInvariant() -notin @('.php','.js','.css')) {
            throw "Unreviewed server file: $relative"
        }
        Add-SelectedFile $relative ('public_html/' + $relative)
    }
}

# Setup materials stay separate from the directory uploaded to the public website.
# Merge the access rules with hosting Basic Authentication / HTTPS BEFORE upload.
Add-SelectedFile '.htaccess' 'setup-private/project.htaccess'
Add-SelectedFile '.env.example' 'setup-private/.env.example'
Add-SelectedFile 'deploy/spaceweb/schema.sql' 'setup-private/schema.sql'
Add-SelectedFile 'deploy/spaceweb/README.md' 'setup-private/README.md'
Add-SelectedFile 'deploy/spaceweb/PERFORMANCE-STAGE1.md' 'setup-private/PERFORMANCE-STAGE1.md'
Add-SelectedFile 'deploy/spaceweb/performance-stage1.htaccess.proposal' 'setup-private/performance-stage1.htaccess.proposal'

$required = @(
    'public_html/components/ServiceFeatures.php', 'public_html/services/Database.php', 'public_html/web-chat.js',
    'public_html/assets/asset-versions.json', 'public_html/assets/vendor/gsap.min.js',
    'public_html/assets/fonts/Inter-LICENSE.txt', 'public_html/assets/alien/idle-manifest.js',
    'public_html/assets/alien/cursor-video/library/legs.webp',
    'public_html/assets/alien/tariffs/idle-manifest.js', 'public_html/assets/alien/tariffs/idle-full.webp',
    'public_html/migrations/015_order_contact_preferences.sql'
)
foreach ($relative in $required) {
    if ($relative -notin $selection.Destination) { throw "Required dependency excluded: $relative" }
}

$mode = 'preview'
if ($OutputDirectory) {
    $outputRoot = [IO.Path]::GetFullPath($OutputDirectory)
    if ($outputRoot.TrimEnd('\','/') -eq $projectRoot.TrimEnd('\','/') -or $outputRoot.StartsWith($projectRoot + [IO.Path]::DirectorySeparatorChar, [StringComparison]::OrdinalIgnoreCase)) {
        throw 'Choose a new output directory OUTSIDE the source project.'
    }
    if (Test-Path -LiteralPath $outputRoot) { throw 'Output directory already exists; nothing will be overwritten.' }
    $parent = Get-Item -LiteralPath (Split-Path -Parent $outputRoot) -Force
    while ($parent) {
        if ($parent.Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'Linked output ancestor' }
        if (-not $parent.Parent) { break }
        $parent = $parent.Parent
    }
    foreach ($entry in $selection) {
        $source = Get-ProjectItem $entry.Source
        $destination = [IO.Path]::GetFullPath((Join-Path $outputRoot $entry.Destination))
        if (-not $destination.StartsWith($outputRoot + [IO.Path]::DirectorySeparatorChar, [StringComparison]::OrdinalIgnoreCase)) { throw 'Invalid output path' }
        [IO.Directory]::CreateDirectory((Split-Path -Parent $destination)) | Out-Null
        [IO.File]::Copy($source.FullName, $destination, $false)
        if ((Get-FileHash -LiteralPath $source.FullName -Algorithm SHA256).Hash -ne (Get-FileHash -LiteralPath $destination -Algorithm SHA256).Hash) { throw "Copy verification failed: $($entry.Source)" }
    }
    $mode = 'copied'
}

[pscustomobject]@{
    Mode=$mode
    PublicFiles=@($selection | Where-Object Destination -like 'public_html/*').Count
    PrivateSetupFiles=@($selection | Where-Object Destination -like 'setup-private/*').Count
    NumberedMigrations=@($selection | Where-Object Destination -like 'public_html/migrations/*').Count
    TotalBytes=($selection | Measure-Object Bytes -Sum).Sum
    LocalEnvCopied=$false
    AccessRules='setup-private/project.htaccess: merge with server rules BEFORE uploading public_html'
} | ConvertTo-Json
