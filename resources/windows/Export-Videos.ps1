#requires -Version 5.1
[CmdletBinding()]
param(
    [switch]$ChooseDrive,
    [switch]$NoPause,
    [switch]$CopyOnly,
    [string]$OnlyPath
)
$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest
[Console]::OutputEncoding = [Text.UTF8Encoding]::new($false)
$OutputEncoding = [Console]::OutputEncoding
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
$base = Join-Path $env:LOCALAPPDATA 'VideoArchive'
$rc = Join-Path $env:LOCALAPPDATA 'Programs\Rclone\rclone.exe'
$binding = Join-Path $base 'disk.json'
$archive = 'Видео олимпиады'
$log = Join-Path $base ('export-' + (Get-Date -Format 'yyyy-MM') + '.log')

function Write-ArchiveEvent([string]$Text) {
    Write-Host $Text
    Add-Content -LiteralPath $log -Encoding UTF8 -Value ("{0}  {1}" -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'), $Text)
}

function Find-ArchiveVolumes {
    foreach ($v in (Get-CimInstance Win32_LogicalDisk -Filter 'DriveType=2 OR DriveType=3')) {
        if (!$v.FileSystem -or !$v.VolumeSerialNumber -or !$v.Size) {continue}
        $letter = $v.DeviceID.Substring(0,1)
        $disk = Get-Partition -DriveLetter $letter -ErrorAction SilentlyContinue | Get-Disk
        if (!$disk -or $disk.BusType -ne 'USB' -or $disk.IsOffline -or $disk.IsReadOnly -or $disk.IsBoot -or $disk.IsSystem){continue}
        [pscustomobject]@{
            Letter = $letter
            Name = "$($v.DeviceID)  $($v.VolumeName)  $($v.FileSystem)  $([math]::Round($v.Size/1GB,2)) ГБ"
            Key = "$($v.VolumeSerialNumber)-$($disk.UniqueId)-$($v.Size)"
            Free = [int64]$v.FreeSpace
            Format = $v.FileSystem
        }
    }
}

function Get-ArchiveVolumes {
    # Some removable drives need a moment to report their partition after waking up.
    for ($try=0; $try -lt 4; $try++) {
        $found = @(Find-ArchiveVolumes)
        if ($found.Count) { return $found }
        if ($try -lt 3) {Start-Sleep -Milliseconds 800}
    }
}

function Confirm-ArchiveVolume {
    $live = @(Get-ArchiveVolumes | Where-Object { $_.Key -eq $volume.Key -and $_.Letter -eq $volume.Letter })
    if ($live.Count -ne 1) { throw 'USB-диск отключён или заменён. Исходный файл сохранён в S3.' }
    return $live[0]
}

function Get-CloudTag([string]$Path, [long]$Size) {
    # Request one byte to read the ETag. The expiring URL never goes to the log.
    $signed = & $rc backend link $remote $Path -o expire=90s --retries 2
    if ($LASTEXITCODE -ne 0 -or !$signed) {throw 'Не удалось получить ссылку для проверки S3.'}
    try {
        $uri = [uri]$signed
        if ($uri.Scheme -ne 'https' -or $uri.Host -ne 's3.cloud.ru') {throw 'Endpoint'}
        $request = [Net.HttpWebRequest]::Create($uri)
        $request.AllowAutoRedirect = $false
        $request.Timeout = 30000
        $request.AddRange(0,0)
        $response = $request.GetResponse()
        try {
            if ([int]$response.StatusCode -ne 206 -or $response.Headers['Content-Range'] -ne "bytes 0-0/$Size") {throw 'Size'}
            $tag = $response.Headers['ETag'].Trim('"')
            if ($tag -notmatch '^[a-fA-F0-9]{32}-[1-9][0-9]*$') {throw 'ETag'}
            return $tag
        } finally {$response.Close()}
    } catch {throw 'Не удалось проверить размер и ETag объекта Cloud.ru. Исходник остаётся в S3.'}
}

function Get-LocalTag([IO.FileStream]$File) {
    # Match the 32 MiB multipart boundaries used by VideoStorage in the portal.
    $buffer = New-Object byte[] (32MB)
    $digest = [Security.Cryptography.MD5]::Create()
    $parts = [IO.MemoryStream]::new()
    $count = 0
    try {
        while ($File.Position -lt $File.Length) {
            $used=0
            while ($used -lt $buffer.Length) {
                $read = $File.Read($buffer,$used,$buffer.Length-$used)
                if ($read -eq 0) {break}
                $used += $read
            }
            if ($used -eq 0) {throw 'Неполное чтение файла с USB-диска.'}
            $hash=$digest.ComputeHash($buffer,0,$used)
            $parts.Write($hash,0,$hash.Length)
            $count++
        }
        $md5 = [BitConverter]::ToString($digest.ComputeHash($parts.ToArray())).Replace('-','').ToLowerInvariant()
        return "$md5-$count"
    } finally {
        $parts.Dispose()
        $digest.Dispose()
    }
}

function New-ArchiveFolder([string]$Parent,[string]$Child) {
    $full=Join-Path $Parent $Child
    if (!(Test-Path -LiteralPath $full)) { [IO.Directory]::CreateDirectory($full) | Out-Null }
    $info = Get-Item -LiteralPath $full -Force
    if (!$info.PSIsContainer -or ($info.Attributes -band [IO.FileAttributes]::ReparsePoint)) {
        throw "Небезопасный путь на диске — $full"
    }
    return $full
}

function Save-CloudVideo($Entry) {
    $path = [string]$Entry.Path
    $size = [long]$Entry.Size
    $segments = $path.Split('/')
    if ($segments.Count -ne 5 -or $segments[0] -notmatch '^\d{4}-\d\d-\d\d$' -or
        $segments[2] -notmatch '^Тур [1-9]\d*$' -or $segments[3] -notmatch '^[a-zA-Z0-9_]{1,64}$' -or
        $segments[4] -notmatch '^.+ \[[a-z0-9]{12}\]\.(mp4|mov|m4v|mkv|avi|webm|mts|m2ts|mpeg|mpg|ts|wmv|3gp|flv)$' -or $size -lt 1) {
        throw "Неизвестный формат имени, объект сохранён в S3 — $path"
    }
    foreach($part in $segments) {
        if (!$part -or $part.Trim(' ','.') -ne $part -or $part -match '[<>:"\\|?*\x00-\x1F]' -or
            $part -match '^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(\.|$)') {throw 'Недопустимое имя файла или папки.'}
    }
    $live = Confirm-ArchiveVolume
    if (($live.Format -match '^FAT') -and $size -ge 4GB) {throw 'Для этого видео нужен диск NTFS или exFAT.'}
    $folder = New-ArchiveFolder ($volume.Letter + ':\') $archive
    foreach ($part in $segments[0..3]) {$folder=New-ArchiveFolder $folder $part}
    $target=Join-Path $folder $segments[4]
    $source="$remote/$path"
    $tag=Get-CloudTag $path $size
    if (!(Test-Path -LiteralPath $target)) {
        if ($live.Free -lt $size + 16MB) {throw 'Закончилось место на внешнем диске. Файл сохранён в S3.'}
        $temp=Join-Path $folder ('.'+[guid]::NewGuid().ToString('N')+'.part')
        & $rc copyto $source $temp --immutable --progress --stats 2s --stats-one-line --retries 3 --low-level-retries 6 --multi-thread-streams 4 --multi-thread-cutoff 64M --no-traverse | Out-Host
        if ($LASTEXITCODE -ne 0) {throw "Ошибка копирования. Файл сохранён в S3 — $path"}
        $null = Confirm-ArchiveVolume
        $write=[IO.File]::Open($temp,'Open','ReadWrite','None')
        try {$write.Flush($true)} finally {$write.Dispose()}
        [IO.File]::Move($temp,$target)
    }
    if ((Get-Item -LiteralPath $target -Force).Attributes -band [IO.FileAttributes]::ReparsePoint) {throw 'Нельзя использовать ссылку вместо файла.'}
    $file=[IO.File]::Open($target,'Open','Read','Read')
    try {
        Write-Host 'Проверяем копию на диске…'
        if ($file.Length -ne $size -or (Get-LocalTag $file) -ne $tag) {throw "Копия не прошла проверку. Файл в S3 сохранён — $path"}
        Write-ArchiveEvent "Копия проверена — $target ($size байт, ETag $tag)"
        if (!$CopyOnly) {
            if ((Get-CloudTag $path $size) -ne $tag) { throw 'Объект изменился. Удаление отменено.' }
            $null = Confirm-ArchiveVolume
            if (!(Test-Path -LiteralPath $target -PathType Leaf)) {throw 'Копия больше недоступна.'}
            & $rc deletefile $source --retries 1
            if ($LASTEXITCODE -ne 0) {throw "Копия готова, но удалить из S3 не удалось — $path"}
            Write-ArchiveEvent "Удалено из S3 — $path"
        }
    } finally {$file.Dispose()}
}

function Start-VideoExport {
    $volumes=@(Get-ArchiveVolumes)
    if (!$volumes.Count) {throw 'Подключите внешний USB-диск и повторите запуск.'}
    if ($ChooseDrive -or !(Test-Path -LiteralPath $binding)) {
        Write-Host 'Выберите USB-диск. После проверки копий на диске оригиналы будут удалены из S3.'
        foreach ($candidate in $volumes) {Write-Host $candidate.Name}
        $letter = (Read-Host 'Введите букву диска').Trim().TrimEnd(':')
        $chosen=@($volumes | Where-Object Letter -eq $letter)
        if ($chosen.Count -ne 1) {throw 'Диск не выбран.'}
        $chosen[0] | Select-Object Key,Name | ConvertTo-Json | Set-Content -LiteralPath $binding -Encoding UTF8
        Write-Host "Выбран диск $($chosen[0].Name)"
        if ($ChooseDrive) {return}
    }
    $known=Get-Content -LiteralPath $binding -Raw -Encoding UTF8 | ConvertFrom-Json
    $candidates=@($volumes | Where-Object Key -eq $known.Key)
    if ($candidates.Count -ne 1) {throw "Подключите выбранный диск $($known.Name) или смените диск с помощью ярлыка выбора."}
    $volume=$candidates[0]
    Write-ArchiveEvent "Диск — $($volume.Name). Свободно $([math]::Round($volume.Free/1GB,2)) ГБ."
    $env:RCLONE_CONFIG=Join-Path $base 'cloud.conf'
    $identity=Import-Clixml -LiteralPath (Join-Path $base 'cloud.xml')
    $env:AWS_ACCESS_KEY_ID=$identity.UserName
    $env:AWS_SECRET_ACCESS_KEY=$identity.GetNetworkCredential().Password
    $bucket=(Get-Content -LiteralPath (Join-Path $base 'bucket.txt') -Raw).Trim()
    $remote="cloudru:$bucket/$archive"
    $listing=& $rc lsjson $remote --recursive --files-only --retries 2
    if ($LASTEXITCODE -ne 0) {throw 'Не удалось прочитать список файлов Cloud.ru.'}
    $items=@(($listing -join [Environment]::NewLine | ConvertFrom-Json) | Where-Object { $_ -and (!$OnlyPath -or $_.Path -ceq $OnlyPath) })
    if (!$items.Count) {Write-ArchiveEvent 'Новых видеозаписей нет.';return}
    $number=0
    foreach ($item in $items) {
        $number++
        Write-Host "[$number/$($items.Count)] $($item.Path)"
        Save-CloudVideo $item
    }
    Write-ArchiveEvent "Готово. Проверено файлов — $number. Можно безопасно извлечь диск."
}

$exitCode=0
$mutex=[Threading.Mutex]::new($false,'Local\CloudRu-Olympiad-Video-Export')
$acquired=$false
try {
    try {$acquired=$mutex.WaitOne(0)} catch [Threading.AbandonedMutexException] {$acquired=$true}
    if (!$acquired) {throw 'Выгрузка уже запущена.'}
    Start-VideoExport
} catch {
    $exitCode=1
    Write-ArchiveEvent ("Остановлено. " + $_.Exception.Message)
} finally {
    $env:AWS_SECRET_ACCESS_KEY=$null
    $env:AWS_ACCESS_KEY_ID=$null
    if ($acquired) {$mutex.ReleaseMutex()}
    $mutex.Dispose()
}
if (!$NoPause) {$null=Read-Host 'Нажмите Enter для закрытия окна'}
exit $exitCode
