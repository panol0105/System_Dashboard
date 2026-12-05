<?php

declare(strict_types=1);

/**
 * SYSTEM-DASHBOARD – SYMCON-MODUL
 *
 * Systemzustand von Symcon als Kachel in der Kachel-Visualisierung (HTML-SDK, Symcon >= 7.1).
 *
 * Design wie Maschinenmonitor / KompressorMonitor:
 * Poppins · Schrift RGB(84,87,90) · Hintergrund RGB(240,240,240)
 * Karten weiß · Statusfarben Grün / Gelb / Rot
 *
 * - Kachel wird einmal geladen, danach kommen nur noch Werte (kein Flackern)
 * - Live-Takt (Standard 10 s) nur solange eine Kachel geöffnet ist, sonst Ruhe-Takt (60 s)
 * - Docker: Container-Werte aus cgroup v2/v1, Host-Werte aus Sys_GetCPUInfo/Sys_GetMemoryInfo
 * - Verlauf 24 h / 7 Tage / 30 Tage aus dem Symcon-Archiv, 1 Wert pro Minute
 * - Eigenmessung: Dauer und Anzahl der eigenen Messungen
 *
 * Öffentliche Funktionen:
 * SYSD_Update(int $InstanceID)           sofort messen und an die Kachel senden
 * SYSD_ResetStatistik(int $InstanceID)   Statistik der aktivsten Skripte zurücksetzen
 * SYSD_Sample(int $InstanceID)           intern (Timer Stichprobe)
 * SYSD_SlowCheck(int $InstanceID)        intern (Timer alle 15 min)
 */
class SystemDashboard extends IPSModule
{
    private const ARCHIVE_GUID   = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';
    private const LIVE_TIMEOUT   = 45;    // s ohne Lebenszeichen der Kachel -> Ruhe
    private const HIST_SECONDS   = 3600;  // Verlauf der Hauptansicht
    private const CACHE_SECONDS  = 300;   // Zwischenspeicher für Archivabfragen
    private const SLOW_SECONDS   = 900;   // seltene Prüfungen
    private const DISK_SECONDS   = 60;
    private const STAT_RESET     = 7 * 86400;

    // Archiv-Variablen: Ident => [Name, Profil, Position]
    private const SERIES = [
        'CPU_Container'  => ['Prozessor Container', 'SYSD.Prozent', 10],
        'CPU_Host'       => ['Prozessor Host', 'SYSD.Prozent', 11],
        'RAM_Container'  => ['Arbeitsspeicher Container', 'SYSD.Prozent', 12],
        'RAM_Host'       => ['Arbeitsspeicher Host', 'SYSD.Prozent', 13],
        'Symcon_CPU'     => ['Symcon-CPU', 'SYSD.Prozent', 14],
        'Symcon_RAM'     => ['Symcon-RAM', 'SYSD.MB', 15],
        'Skript_Threads' => ['Skript-Threads belegt', 'SYSD.Anzahl', 16],
        'Disk'           => ['Datenträger belegt', 'SYSD.Prozent', 17],
        'Temp'           => ['CPU-Temperatur', 'SYSD.Grad', 18],
    ];

    // Welche Kurven gehören zu welcher Karte
    private const CARDS = [
        'verlauf' => ['CPU_Container', 'CPU_Host', 'RAM_Container', 'RAM_Host', 'Symcon_CPU', 'Symcon_RAM', 'Skript_Threads', 'Disk', 'Temp'],
        'cpu'     => ['CPU_Container', 'CPU_Host', 'Temp'],
        'ram'     => ['RAM_Container', 'RAM_Host', 'Symcon_RAM'],
        'disk'    => ['Disk'],
        'ips'     => ['Symcon_CPU', 'Symcon_RAM', 'Skript_Threads'],
    ];

    private const RANGES = ['24h' => [86400, 5], '7d' => [604800, 0], '30d' => [2592000, 0]];

    /** Bezeichnung des Threads, in dem dieser Aufruf läuft (wird bei den Skript-Threads ausgelassen) */
    private $eigenerAufruf = '';

    // ============================================
    // 1. LEBENSZYKLUS
    // ============================================

    public function Create()
    {
        parent::Create();

        $this->RegisterPropertyString('Title', 'System');
        $this->RegisterPropertyBoolean('ShowTitle', false);
        $this->RegisterPropertyInteger('TopOffset', 46);
        $this->RegisterPropertyInteger('MobileScale', 80);
        $this->RegisterPropertyString('Font', 'lokal');
        $this->RegisterPropertyString('ShowMode', 'auto');
        $this->RegisterPropertyBoolean('TopScripts', true);

        $this->RegisterPropertyInteger('LiveInterval', 10);
        $this->RegisterPropertyInteger('IdleInterval', 60);
        $this->RegisterPropertyInteger('SampleInterval', 2);

        $this->RegisterPropertyBoolean('Archive', true);
        $this->RegisterPropertyInteger('ArchiveID', 0);
        $this->RegisterPropertyInteger('MaxRange', 30);

        $this->RegisterPropertyInteger('WarnPct', 85);
        $this->RegisterPropertyInteger('ErrPct', 95);
        $this->RegisterPropertyInteger('TempWarn', 70);
        $this->RegisterPropertyInteger('TempErr', 80);
        $this->RegisterPropertyInteger('LogWarnMB', 1024);
        $this->RegisterPropertyInteger('ScriptWarnSec', 30);

        $this->RegisterTimer('Messung', 0, 'SYSD_Update($_IPS[\'TARGET\']);');
        $this->RegisterTimer('Stichprobe', 0, 'SYSD_Sample($_IPS[\'TARGET\']);');
        $this->RegisterTimer('Langsam', 0, 'SYSD_SlowCheck($_IPS[\'TARGET\']);');

        if (method_exists($this, 'SetVisualizationType')) {
            $this->SetVisualizationType(1);
        }
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        if (method_exists($this, 'SetVisualizationType')) {
            $this->SetVisualizationType(1);
        }
        $this->RegisterMessage(0, IPS_KERNELSTARTED);

        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        $this->Init();
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        $this->eigenerAufruf = 'MessageSink';
        switch ($Message) {
            case IPS_KERNELSTARTED:
                $this->Init();
                break;

            case IM_CHANGESTATUS:
                $err = $this->ReadJson('InstErr');
                $key = (string) $SenderID;
                $status = (int) ($Data[0] ?? 0);
                if ($status >= 200 && IPS_ObjectExists($SenderID)) {
                    $err[$key] = [IPS_GetLocation($SenderID), $status];
                } else {
                    unset($err[$key]);
                }
                $this->WriteJson('InstErr', $err);
                if ($this->IsLive()) {
                    $this->Measure(false);
                }
                break;
        }
    }

    public function RequestAction($Ident, $Value)
    {
        $this->eigenerAufruf = 'RequestAction';
        switch ($Ident) {
            case 'Sichtbar':
                // Lebenszeichen der Kachel
                $this->SetBuffer('LastSeen', (string) time());
                if ($this->GetBuffer('Mode') !== 'live') {
                    $this->SetMode(true);
                    $this->Measure(true);
                } elseif ($Value === 'init') {
                    $this->Measure(true);
                }
                break;

            case 'Verlauf':
                $q = is_array($Value) ? $Value : json_decode((string) $Value, true);
                if (is_array($q)) {
                    $this->SendHistory($q);
                }
                break;

            case 'ResetStatistik':
                $this->ResetStatistik();
                break;

            default:
                throw new Exception('Invalid Ident');
        }
    }

    public function GetVisualizationTile()
    {
        // Kachel wird geöffnet -> Live
        $this->SetBuffer('LastSeen', (string) time());
        if ($this->GetBuffer('Mode') !== 'live') {
            $this->SetMode(true);
        }

        $font = $this->FontCss();
        $kopf = '<style>:root{--top:' . max(0, $this->ReadPropertyInteger('TopOffset')) . 'px;--um:' . $this->MobileScale() . '}</style>';
        $html = (string) @file_get_contents(__DIR__ . '/module.html');
        $init = [
            'typ'    => 'full',
            'state'  => json_decode($this->GetBuffer('State'), true),
            'hist'   => $this->ReadJson('Hist'),
        ];
        $json = json_encode($init, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE);

        return str_replace(
            ['<!--%%FONT%%-->', '/*%%INIT%%*/null'],
            [trim($font) . $kopf, $json !== false ? $json : 'null'],
            $html
        );
    }

    public function GetConfigurationForm()
    {
        $form = json_decode((string) file_get_contents(__DIR__ . '/form.json'), true);
        $s = json_decode($this->GetBuffer('Static'), true);
        if (!is_array($s)) {
            $s = $this->DetectStatic();
        }

        $info = [];
        $info[] = $s['container'] ? 'Docker-/Container-Umgebung erkannt' : 'kein Container erkannt';
        if ($s['cgroup'] !== '') {
            $info[] = 'cgroup ' . $s['cgroup'];
            $info[] = 'CPU-Limit: ' . ($s['cpuLimit'] > 0 ? self::N($s['cpuLimit'], 1) . ' Kerne' : 'keins');
            $info[] = 'RAM-Limit: ' . ($s['memLimit'] > 0 ? self::N($s['memLimit'] / 1073741824, 1) . ' GB' : 'keins');
        }
        $info[] = 'CPU-Temperatur: ' . ($s['temp'] ? 'vorhanden' : 'nicht lesbar');
        $ac = $this->ArchiveID();
        $info[] = 'Archiv: ' . ($ac > 0 ? '#' . $ac : 'keine Instanz gefunden');
        $info[] = 'Poppins: ' . count($s['fonts']) . ' von 3 Schnitten gefunden (Regular, SemiBold, Bold)';

        array_unshift($form['elements'], [
            'type'    => 'Label',
            'caption' => 'Erkannt: ' . implode(' · ', $info),
        ]);

        return json_encode($form);
    }

    // ============================================
    // 2. ÖFFENTLICHE FUNKTIONEN
    // ============================================

    public function Update()
    {
        $this->eigenerAufruf = '';
        $this->Measure(false);
    }

    public function ResetStatistik()
    {
        $this->WriteJson('Top', ['seit' => time(), 'proben' => 0, 'treffer' => []]);
        $this->Measure(false);
    }

    /** Stichprobe für die Statistik der aktivsten Skripte (nur live) */
    public function Sample()
    {
        $this->eigenerAufruf = '';
        if (!$this->IsLive()) {
            $this->SetMode(false);
            return;
        }
        $t0 = hrtime(true);

        $top = $this->ReadJson('Top');
        if (!isset($top['seit']) || time() - $top['seit'] > self::STAT_RESET) {
            $top = ['seit' => time(), 'proben' => 0, 'treffer' => []];
        }
        foreach ($this->BusyThreads() as [$name]) {
            $top['treffer'][$name] = ($top['treffer'][$name] ?? 0) + 1;
        }
        $top['proben']++;
        if (count($top['treffer']) > 200) {
            arsort($top['treffer']);
            $top['treffer'] = array_slice($top['treffer'], 0, 100, true);
        }
        $this->WriteJson('Top', $top);

        $this->SelfStat('SelfS', (hrtime(true) - $t0) / 1e6, true, 0);
    }

    /** Seltene Prüfungen: Instanzen, Skripte, Objektzahlen, Log-Ordner */
    public function SlowCheck()
    {
        $this->eigenerAufruf = '';
        $t0 = hrtime(true);

        $instanzen = IPS_GetInstanceList();
        $reg = $this->ReadJson('Reg');
        $err = [];
        foreach ($instanzen as $id) {
            $status = (int) (IPS_GetInstance($id)['InstanceStatus'] ?? 0);
            if ($status >= 200) {
                $err[(string) $id] = [IPS_GetLocation($id), $status];
            }
            if (!isset($reg[(string) $id])) {
                $this->RegisterMessage($id, IM_CHANGESTATUS);
                $reg[(string) $id] = 1;
            }
        }
        $this->WriteJson('Reg', $reg);
        $this->WriteJson('InstErr', $err);

        $skripte = IPS_GetScriptList();
        $broken = [];
        foreach ($skripte as $id) {
            if (!empty(IPS_GetScript($id)['ScriptIsBroken'])) {
                $broken[] = IPS_GetLocation($id);
            }
        }

        $logGroesse = 0;
        $logDir = rtrim(IPS_GetLogDir(), '/\\') . DIRECTORY_SEPARATOR;
        foreach (@scandir($logDir) ?: [] as $datei) {
            if ($datei !== '.' && $datei !== '..' && is_file($logDir . $datei)) {
                $logGroesse += (int) @filesize($logDir . $datei);
            }
        }

        $this->WriteJson('Slow', [
            't'        => time(),
            'inst'     => count($instanzen),
            'skripte'  => count($skripte),
            'broken'   => $broken,
            'vars'     => count(IPS_GetVariableList()),
            'events'   => count(IPS_GetEventList()),
            'log'      => $logGroesse,
        ]);

        $this->SelfStat('SelfS', (hrtime(true) - $t0) / 1e6, false, 0);
    }

    // ============================================
    // 3. START
    // ============================================

    private function Init(): void
    {
        $this->CreateProfiles();

        $s = $this->DetectStatic();
        $this->SetBuffer('Static', json_encode($s));

        $this->MaintainSeries($s);
        $this->SlowCheck();

        $this->SetTimerInterval('Langsam', self::SLOW_SECONDS * 1000);
        $this->SetBuffer('Mode', '');
        $this->SetMode($this->IsLive());
        $this->Measure(false);
    }

    private function SetMode(bool $live): void
    {
        $live_s = max(5, $this->ReadPropertyInteger('LiveInterval'));
        $idle_s = max(30, $this->ReadPropertyInteger('IdleInterval'));
        $smp_s  = max(1, $this->ReadPropertyInteger('SampleInterval'));

        $this->SetTimerInterval('Messung', ($live ? $live_s : $idle_s) * 1000);
        $this->SetTimerInterval('Stichprobe', ($live && $this->ReadPropertyBoolean('TopScripts')) ? $smp_s * 1000 : 0);
        $this->SetBuffer('Mode', $live ? 'live' : 'ruhe');
    }

    private function IsLive(): bool
    {
        return time() - (int) $this->GetBuffer('LastSeen') <= self::LIVE_TIMEOUT;
    }

    private function DetectStatic(): array
    {
        $s = [];
        $s['host'] = gethostname() ?: '–';
        $s['os'] = php_uname('s') . ' ' . php_uname('r');
        $rel = @parse_ini_file('/etc/os-release');
        if (is_array($rel) && !empty($rel['PRETTY_NAME'])) {
            $s['os'] = (string) $rel['PRETTY_NAME'];
        }
        $s['platform'] = function_exists('IPS_GetKernelPlatform') ? (string) @IPS_GetKernelPlatform() : PHP_OS_FAMILY;
        $s['version'] = IPS_GetKernelVersion();
        $s['php'] = PHP_VERSION;
        $s['linux'] = PHP_OS_FAMILY === 'Linux';

        // Container erkennen
        $cg1 = (string) @file_get_contents('/proc/1/cgroup');
        $s['container'] = is_file('/.dockerenv') || is_file('/run/.containerenv')
            || (bool) preg_match('/docker|kubepods|containerd|lxc|libpod/', $cg1);

        // cgroup-Dateien
        $s['cgroup'] = '';
        $s['cg'] = [];
        if (is_file('/sys/fs/cgroup/cpu.stat') && is_file('/sys/fs/cgroup/memory.current')) {
            $s['cgroup'] = 'v2';
            $s['cg'] = ['cpu' => '/sys/fs/cgroup/cpu.stat', 'mem' => '/sys/fs/cgroup/memory.current', 'stat' => '/sys/fs/cgroup/memory.stat'];
        } else {
            foreach (['/sys/fs/cgroup/cpuacct/cpuacct.usage', '/sys/fs/cgroup/cpu,cpuacct/cpuacct.usage'] as $f) {
                if (is_file($f) && is_file('/sys/fs/cgroup/memory/memory.usage_in_bytes')) {
                    $s['cgroup'] = 'v1';
                    $s['cg'] = ['cpu' => $f, 'mem' => '/sys/fs/cgroup/memory/memory.usage_in_bytes', 'stat' => '/sys/fs/cgroup/memory/memory.stat'];
                    break;
                }
            }
        }

        // Host
        $cores = 0;
        foreach (array_keys((array) @Sys_GetCPUInfo()) as $k) {
            if (strpos((string) $k, 'CPU_') === 0 && $k !== 'CPU_AVG') {
                $cores++;
            }
        }
        $s['hostCores'] = max(1, $cores);
        $mem = (array) @Sys_GetMemoryInfo();
        $hostTotal = (float) ($mem['TOTALPHYSICAL'] ?? 0);

        // Limits
        $s['cpuLimit'] = 0.0;
        $s['memLimit'] = 0.0;
        if ($s['cgroup'] === 'v2') {
            $cm = preg_split('/\s+/', trim((string) @file_get_contents('/sys/fs/cgroup/cpu.max')));
            if (isset($cm[1]) && $cm[0] !== 'max' && (float) $cm[1] > 0) {
                $s['cpuLimit'] = (float) $cm[0] / (float) $cm[1];
            }
            $mm = trim((string) @file_get_contents('/sys/fs/cgroup/memory.max'));
            if ($mm !== '' && $mm !== 'max') {
                $s['memLimit'] = (float) $mm;
            }
        } elseif ($s['cgroup'] === 'v1') {
            $dir = dirname($s['cg']['cpu']);
            $q = (float) trim((string) @file_get_contents($dir . '/cpu.cfs_quota_us'));
            $p = (float) trim((string) @file_get_contents($dir . '/cpu.cfs_period_us'));
            if ($q > 0 && $p > 0) {
                $s['cpuLimit'] = $q / $p;
            }
            $ml = (float) trim((string) @file_get_contents('/sys/fs/cgroup/memory/memory.limit_in_bytes'));
            if ($ml > 0 && ($hostTotal <= 0 || $ml < $hostTotal)) {
                $s['memLimit'] = $ml;
            }
        }

        // Anzeige
        $mode = $this->ReadPropertyString('ShowMode');
        $hasCg = $s['cgroup'] !== '';
        $s['showContainer'] = $hasCg && (($mode === 'auto' && $s['container']) || $mode === 'both' || $mode === 'container');
        $s['showHost'] = !$s['showContainer'] || $mode === 'auto' || $mode === 'both' || $mode === 'host';

        // Symcon-Prozess
        $s['clk'] = 100;
        $s['pid'] = getmypid();
        if ($s['linux']) {
            $clk = (int) trim((string) @shell_exec('getconf CLK_TCK 2>/dev/null'));
            if ($clk > 0) {
                $s['clk'] = $clk;
            }
            $comm = (string) @file_get_contents('/proc/' . $s['pid'] . '/comm');
            if (stripos($comm, 'symcon') === false) {
                $p = trim((string) @shell_exec('pidof symcon 2>/dev/null'));
                if ($p !== '') {
                    $s['pid'] = (int) explode(' ', $p)[0];
                }
            }
        }

        // Temperatur
        $t = @file_get_contents('/sys/class/thermal/thermal_zone0/temp');
        $s['temp'] = $t !== false && is_numeric(trim($t));

        // Schrift
        $s['fontDir'] = IPS_GetKernelDir() . 'webfront' . DIRECTORY_SEPARATOR . 'user' . DIRECTORY_SEPARATOR . 'fonts' . DIRECTORY_SEPARATOR;
        $s['fonts'] = self::FontFiles($s['fontDir']);

        return $s;
    }

    // ============================================
    // 4. MESSUNG
    // ============================================

    private function Measure(bool $full): void
    {
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        $t0 = hrtime(true);

        $s = json_decode($this->GetBuffer('Static'), true);
        if (!is_array($s)) {
            $s = $this->DetectStatic();
            $this->SetBuffer('Static', json_encode($s));
        }

        $live = $this->IsLive();
        if (($this->GetBuffer('Mode') === 'live') !== $live) {
            $this->SetMode($live);
        }

        $now = microtime(true);
        $prev = $this->ReadJson('Prev');
        $next = ['t' => $now];

        // --- Host CPU ---
        $ci = (array) @Sys_GetCPUInfo();
        $kerne = [];
        foreach ($ci as $k => $v) {
            if (strpos((string) $k, 'CPU_') === 0 && $k !== 'CPU_AVG') {
                $kerne[(int) substr((string) $k, 4)] = round((float) $v);
            }
        }
        ksort($kerne);
        $cpuHost = isset($ci['CPU_AVG']) ? (float) $ci['CPU_AVG'] : null;
        $load = ($s['linux'] && function_exists('sys_getloadavg')) ? @sys_getloadavg() : false;

        // --- Host RAM ---
        $mi = (array) @Sys_GetMemoryInfo();
        $hTotal = (float) ($mi['TOTALPHYSICAL'] ?? 0);
        $hUsed = $hTotal - (float) ($mi['AVAILPHYSICAL'] ?? 0);
        $hPct = $hTotal > 0 ? $hUsed / $hTotal * 100 : null;

        // --- Container ---
        $cCpu = null;
        $cMem = null;
        $cMemPct = null;
        $availCores = (float) $s['hostCores'];
        if ($s['showContainer']) {
            if ($s['cpuLimit'] > 0) {
                $availCores = min($availCores, (float) $s['cpuLimit']);
            }
            $usec = $this->ReadCgroupCpu($s);
            if ($usec !== null) {
                $next['cg'] = $usec;
                if (isset($prev['cg'], $prev['t']) && $now > $prev['t'] && $usec >= $prev['cg']) {
                    $cCpu = min(100, ($usec - $prev['cg']) / 1e6 / (($now - $prev['t']) * $availCores) * 100);
                }
            }
            $cMem = $this->ReadCgroupMem($s);
            $ref = $s['memLimit'] > 0 ? $s['memLimit'] : $hTotal;
            if ($cMem !== null && $ref > 0) {
                $cMemPct = $cMem / $ref * 100;
            }
        }

        // --- Symcon-Prozess ---
        $ipsCpu = null;
        $ipsRam = null;
        $ipsThr = null;
        if ($s['linux']) {
            $stat = @file_get_contents('/proc/' . $s['pid'] . '/stat');
            if ($stat !== false) {
                $f = explode(' ', trim(substr($stat, strrpos($stat, ')') + 2)));
                if (isset($f[12])) {
                    $sec = ((int) $f[11] + (int) $f[12]) / $s['clk'];
                    $next['ips'] = $sec;
                    if (isset($prev['ips'], $prev['t']) && $now > $prev['t'] && $sec >= $prev['ips']) {
                        $ipsCpu = min(100, ($sec - $prev['ips']) / (($now - $prev['t']) * $availCores) * 100);
                    }
                }
            }
            $st = @file_get_contents('/proc/' . $s['pid'] . '/status');
            if ($st !== false) {
                if (preg_match('/^VmRSS:\s+(\d+)/m', $st, $m)) {
                    $ipsRam = (float) $m[1] * 1024;
                }
                if (preg_match('/^Threads:\s+(\d+)/m', $st, $m)) {
                    $ipsThr = (int) $m[1];
                }
            }
        }
        if ($ipsRam === null || $ipsThr === null) {
            $pi = (array) @Sys_GetProcessInfo();
            $ipsRam = $ipsRam ?? (float) ($pi['IPS_WORKINGSETSIZE'] ?? 0);
            $ipsThr = $ipsThr ?? (int) ($pi['IPS_NUMTHREADS'] ?? 0);
        }

        // --- Skript-Threads ---
        $busy = $this->BusyThreads($total);
        usort($busy, fn ($a, $b) => $b[1] <=> $a[1]);

        // --- Datenträger (alle 60 s) ---
        $disk = $this->ReadJson('Disk');
        if (!isset($disk['t']) || time() - $disk['t'] >= self::DISK_SECONDS) {
            $dir = IPS_GetKernelDir();
            $disk = ['t' => time(), 'total' => (float) @disk_total_space($dir), 'frei' => (float) @disk_free_space($dir)];
            $this->WriteJson('Disk', $disk);
        }
        $diskPct = $disk['total'] > 0 ? ($disk['total'] - $disk['frei']) / $disk['total'] * 100 : null;

        // --- Temperatur ---
        $temp = null;
        if ($s['temp']) {
            $t = @file_get_contents('/sys/class/thermal/thermal_zone0/temp');
            if ($t !== false && is_numeric(trim($t))) {
                $temp = (float) trim($t) / 1000;
            }
        }

        $this->WriteJson('Prev', $next);

        // --- seltene Werte ---
        $slow = $this->ReadJson('Slow');
        $instErr = $this->ReadJson('InstErr');

        // --- Meldungen ---
        $meld = $this->Messages($s, $cpuHost, $cCpu, $hPct, $cMemPct, $diskPct, $temp, $slow, $instErr, $busy, $total);

        // --- Archiv ---
        $mainCpu = $s['showContainer'] ? $cCpu : $cpuHost;
        $mainRam = $s['showContainer'] ? $cMemPct : $hPct;
        $this->Archive([
            'CPU_Container'  => $cCpu,
            'CPU_Host'       => $cpuHost,
            'RAM_Container'  => $cMemPct,
            'RAM_Host'       => $hPct,
            'Symcon_CPU'     => $ipsCpu,
            'Symcon_RAM'     => $ipsRam !== null ? $ipsRam / 1048576 : null,
            'Skript_Threads' => (float) count($busy),
            'Disk'           => $diskPct,
            'Temp'           => $temp,
        ], $live);

        // --- Verlauf der Hauptansicht ---
        $punkt = [time(), self::R($mainCpu), self::R($mainRam), self::R($ipsCpu, 2)];
        $hist = $this->ReadJson('Hist');
        $hist[] = $punkt;
        $grenze = time() - self::HIST_SECONDS;
        while (count($hist) > 0 && $hist[0][0] < $grenze) {
            array_shift($hist);
        }
        $this->WriteJson('Hist', $hist);

        // --- Statistik aktivste Skripte ---
        $top = null;
        if ($this->ReadPropertyBoolean('TopScripts')) {
            $tp = $this->ReadJson('Top');
            if (!empty($tp['treffer']) && ($tp['proben'] ?? 0) > 0) {
                arsort($tp['treffer']);
                $liste = [];
                foreach (array_slice($tp['treffer'], 0, 6, true) as $name => $n) {
                    $liste[] = [$name, $n, round($n / $tp['proben'] * 100, 2)];
                }
                $top = ['proben' => $tp['proben'], 'seit' => $tp['seit'], 'liste' => $liste];
            }
        }

        // --- Zustand für die Kachel ---
        $kStart = IPS_GetKernelStartTime();
        $upRoh = $s['linux'] ? @file_get_contents('/proc/uptime') : false;
        $state = [
            't'      => time(),
            'modus'  => $live ? 'live' : 'ruhe',
            'takt'   => [max(5, $this->ReadPropertyInteger('LiveInterval')), max(30, $this->ReadPropertyInteger('IdleInterval')), max(1, $this->ReadPropertyInteger('SampleInterval'))],
            'titel'  => $this->ReadPropertyString('Title'),
            'kopf'   => [$this->ReadPropertyBoolean('ShowTitle'), max(0, $this->ReadPropertyInteger('TopOffset')), $this->MobileScale()],
            'sys'    => [
                'host'      => $s['host'],
                'os'        => $s['os'],
                'platform'  => $s['platform'],
                'version'   => $s['version'],
                'php'       => $s['php'],
                'start'     => $kStart,
                'uptime'    => $upRoh !== false ? (int) explode(' ', $upRoh)[0] : null,
                'container' => $s['container'],
                'cgroup'    => $s['cgroup'],
            ],
            'show'   => ['c' => $s['showContainer'], 'h' => $s['showHost']],
            'cpu'    => [
                'c'      => self::R($cCpu),
                'cLimit' => $s['cpuLimit'] > 0 ? round($s['cpuLimit'], 2) : null,
                'h'      => self::R($cpuHost),
                'hCores' => $s['hostCores'],
                'kerne'  => count($kerne) <= 16 ? array_values($kerne) : [],
                'load'   => is_array($load) ? array_map(fn ($l) => round($l, 2), $load) : null,
                'temp'   => self::R($temp),
            ],
            'ram'    => [
                'c'      => $cMem,
                'cPct'   => self::R($cMemPct),
                'cLimit' => $s['memLimit'] > 0 ? $s['memLimit'] : null,
                'h'      => $hUsed,
                'hPct'   => self::R($hPct),
                'hTotal' => $hTotal,
            ],
            'disk'   => ['pct' => self::R($diskPct), 'frei' => $disk['frei'], 'total' => $disk['total'], 'log' => $slow['log'] ?? 0, 'pfad' => IPS_GetKernelDir()],
            'ips'    => ['cpu' => self::R($ipsCpu, 2), 'ram' => $ipsRam, 'thr' => $ipsThr, 'busy' => count($busy), 'total' => $total],
            'laufend' => array_slice($busy, 0, 6),
            'top'    => $top,
            'topAn'  => $this->ReadPropertyBoolean('TopScripts'),
            'meld'   => $meld,
            'obj'    => [
                'inst'      => $slow['inst'] ?? 0,
                'instErr'   => count($instErr),
                'skripte'   => $slow['skripte'] ?? 0,
                'skriptErr' => count($slow['broken'] ?? []),
                'vars'      => $slow['vars'] ?? 0,
                'events'    => $slow['events'] ?? 0,
            ],
            'archiv' => $this->ReadPropertyBoolean('Archive') && $this->ArchiveID() > 0,
            'serien' => $this->ReadJson('Serien'),
            'maxRange' => $this->ReadPropertyInteger('MaxRange') >= 30 ? 30 : 7,
            'grenze' => [$this->ReadPropertyInteger('WarnPct'), $this->ReadPropertyInteger('ErrPct')],
        ];

        $ms = (hrtime(true) - $t0) / 1e6;
        $state['eigen'] = $this->SelfSummary($live, $ms);

        $this->SetBuffer('State', json_encode($state));

        // --- senden ---
        $bytes = 0;
        if ($live && method_exists($this, 'UpdateVisualizationValue')) {
            // Live-Updates enthalten nur, was sich ändern kann; Festes kam mit der Kachel bzw. 'full'
            $fest = ['titel' => 0, 'kopf' => 0, 'sys' => 0, 'show' => 0, 'takt' => 0, 'serien' => 0, 'maxRange' => 0, 'grenze' => 0, 'topAn' => 0, 'archiv' => 0];
            $msg = $full
                ? ['typ' => 'full', 'state' => $state, 'hist' => $hist]
                : ['typ' => 'live', 'state' => array_diff_key($state, $fest), 'punkt' => $punkt];
            $json = json_encode($msg, JSON_UNESCAPED_UNICODE);
            $bytes = $full ? 0 : strlen($json);
            $this->UpdateVisualizationValue($json);
        }

        $this->SelfStat('SelfU', (hrtime(true) - $t0) / 1e6, $live, $bytes);
    }

    /**
     * Belegte Skript-Threads als [Name, Laufzeit s].
     * Aufrufe dieses Moduls (eigene Timer, eigener RequestAction/MessageSink) werden nicht mitgezählt.
     */
    private function BusyThreads(&$total = 0): array
    {
        $eigeneTimer = ['Timer: Messung' => 1, 'Timer: Stichprobe' => 1, 'Timer: Langsam' => 1];
        $eigenerAufruf = $this->eigenerAufruf;   // höchstens ein solcher Thread ist dieser Aufruf
        $liste = IPS_GetScriptThreadList();
        $total = count($liste);
        $busy = [];
        foreach ($liste as $tid) {
            $t = IPS_GetScriptThread($tid);
            $start = (int) ($t['StartTime'] ?? 0);
            if ($start === 0) {
                continue;
            }
            $sid = (int) ($t['ScriptID'] ?? 0);
            $file = trim((string) ($t['FilePath'] ?? ''));
            if (isset($eigeneTimer[$file])) {
                continue;
            }
            if ($eigenerAufruf !== '' && $file === $eigenerAufruf) {
                $eigenerAufruf = '';
                continue;
            }
            if ($sid > 0 && IPS_ObjectExists($sid)) {
                $name = IPS_GetLocation($sid);
            } elseif ($file === '') {
                $name = 'Modul / Sonstiges';
            } elseif (preg_match('/\.php$/i', $file) && strpos($file, "\n") === false) {
                $name = basename($file);
            } elseif (preg_match('/^(Timer: |RequestAction|MessageSink|ReceiveData|ForwardData)/', $file)) {
                $name = $file;
            } else {
                // direkt ausgeführter Skripttext (z. B. IPS_RunScriptText)
                $text = preg_replace('/\s+/', ' ', $file);
                $name = 'Skripttext: ' . (mb_strlen($text) > 40 ? mb_substr($text, 0, 40) . ' …' : $text);
            }
            $busy[] = [$name, max(0, time() - $start)];
        }
        return $busy;
    }

    private function ReadCgroupCpu(array $s): ?float
    {
        $roh = @file_get_contents($s['cg']['cpu']);
        if ($roh === false) {
            return null;
        }
        if ($s['cgroup'] === 'v2') {
            return preg_match('/^usage_usec\s+(\d+)/m', $roh, $m) ? (float) $m[1] : null;
        }
        return is_numeric(trim($roh)) ? (float) trim($roh) / 1000 : null;   // v1: ns -> µs
    }

    private function ReadCgroupMem(array $s): ?float
    {
        $roh = @file_get_contents($s['cg']['mem']);
        if ($roh === false || !is_numeric(trim($roh))) {
            return null;
        }
        $used = (float) trim($roh);
        $stat = (string) @file_get_contents($s['cg']['stat']);
        $key = $s['cgroup'] === 'v2' ? 'inactive_file' : 'total_inactive_file';
        if (preg_match('/^' . $key . '\s+(\d+)/m', $stat, $m)) {
            $used -= (float) $m[1];
        }
        return max(0.0, $used);
    }

    private function Messages(array $s, ?float $cpuHost, ?float $cCpu, ?float $hPct, ?float $cMemPct, ?float $diskPct, ?float $temp, array $slow, array $instErr, array $busy, int $total): array
    {
        $warn = $this->ReadPropertyInteger('WarnPct');
        $err = $this->ReadPropertyInteger('ErrPct');
        $m = [];

        foreach ($instErr as [$name, $status]) {
            $m[] = ['error', $name, 'Instanz meldet Fehler (Status ' . $status . ')'];
        }
        foreach ($slow['broken'] ?? [] as $name) {
            $m[] = ['error', $name, 'Skript ist fehlerhaft'];
        }

        $werte = [];
        if ($s['showContainer']) {
            $werte['Prozessor Container'] = $cCpu;
            $werte['Arbeitsspeicher Container'] = $cMemPct;
        }
        if ($s['showHost']) {
            $werte['Prozessor Host'] = $cpuHost;
            $werte['Arbeitsspeicher Host'] = $hPct;
        }
        $werte['Datenträger'] = $diskPct;
        foreach ($werte as $name => $v) {
            if ($v !== null && $v >= $warn) {
                $m[] = [$v >= $err ? 'error' : 'warn', $name . ': ' . self::N($v) . ' %', 'Grenzwert ' . $warn . ' % überschritten'];
            }
        }

        if ($temp !== null && $temp >= $this->ReadPropertyInteger('TempWarn')) {
            $m[] = [$temp >= $this->ReadPropertyInteger('TempErr') ? 'error' : 'warn', 'CPU-Temperatur: ' . self::N($temp, 1) . ' °C',
                'Grenzwert ' . $this->ReadPropertyInteger('TempWarn') . ' °C überschritten'];
        }
        $logMB = ($slow['log'] ?? 0) / 1048576;
        if ($logMB > $this->ReadPropertyInteger('LogWarnMB')) {
            $m[] = ['warn', 'Log-Ordner: ' . self::N($logMB) . ' MB', 'größer als ' . self::N($this->ReadPropertyInteger('LogWarnMB')) . ' MB'];
        }
        if ($total > 0 && count($busy) / $total >= 0.8) {
            $m[] = ['warn', 'Skript-Threads: ' . count($busy) . ' / ' . $total, 'fast alle Threads belegt'];
        }
        foreach ($busy as [$name, $sec]) {
            if ($sec >= $this->ReadPropertyInteger('ScriptWarnSec')) {
                $m[] = ['warn', $name, 'läuft seit ' . $sec . ' s'];
            }
        }
        if ($this->ReadPropertyString('Font') === 'lokal' && count($s['fonts']) === 0) {
            $m[] = ['info', 'Schrift Poppins fehlt', 'in ' . $s['fontDir']];
        }
        if ($this->ReadPropertyBoolean('Archive') && $this->ArchiveID() === 0) {
            $m[] = ['info', 'Kein Archiv gefunden', 'Verlauf im Popup nur für die letzte Stunde'];
        }

        $ord = ['error' => 0, 'warn' => 1, 'info' => 2];
        usort($m, fn ($a, $b) => $ord[$a[0]] <=> $ord[$b[0]]);
        return $m;
    }

    // ============================================
    // 5. ARCHIV
    // ============================================

    private function ArchiveID(): int
    {
        $id = $this->ReadPropertyInteger('ArchiveID');
        if ($id > 0 && IPS_InstanceExists($id)) {
            return $id;
        }
        $list = IPS_GetInstanceListByModuleID(self::ARCHIVE_GUID);
        return count($list) > 0 ? (int) $list[0] : 0;
    }

    private function MaintainSeries(array $s): void
    {
        $on = $this->ReadPropertyBoolean('Archive');
        $need = [
            'CPU_Container'  => $s['showContainer'],
            'CPU_Host'       => $s['showHost'],
            'RAM_Container'  => $s['showContainer'],
            'RAM_Host'       => $s['showHost'],
            'Symcon_CPU'     => $s['linux'],
            'Symcon_RAM'     => true,
            'Skript_Threads' => true,
            'Disk'           => true,
            'Temp'           => $s['temp'],
        ];
        $serien = [];
        foreach (self::SERIES as $ident => [$name, $profil, $pos]) {
            $this->MaintainVariable($ident, $name, 2, $profil, $pos, $on && $need[$ident]);
            if ($on && $need[$ident]) {
                $serien[] = $ident;
            }
        }
        $this->WriteJson('Serien', $serien);

        $ac = $this->ArchiveID();
        if (!$on || $ac === 0 || !function_exists('AC_SetLoggingStatus')) {
            return;
        }
        $changed = false;
        foreach ($serien as $ident) {
            $vid = $this->GetIDForIdent($ident);
            if ($vid > 0 && !AC_GetLoggingStatus($ac, $vid)) {
                AC_SetLoggingStatus($ac, $vid, true);
                AC_SetAggregationType($ac, $vid, 0);
                $changed = true;
            }
        }
        if ($changed) {
            IPS_ApplyChanges($ac);
        }
    }

    /** Sammelt Werte und schreibt je Minute einen Wert pro Variable */
    private function Archive(array $werte, bool $live): void
    {
        if (!$this->ReadPropertyBoolean('Archive')) {
            return;
        }
        $min = intdiv(time(), 60);
        $acc = $this->ReadJson('Acc');
        if (!empty($acc['n']) && ($acc['m'] ?? 0) !== $min) {
            $this->FlushArchive($acc);
            $acc = [];
        }
        $acc['m'] = $min;
        $acc['n'] = ($acc['n'] ?? 0) + 1;
        foreach ($werte as $ident => $v) {
            if ($v !== null) {
                $acc['s'][$ident][0] = ($acc['s'][$ident][0] ?? 0) + $v;
                $acc['s'][$ident][1] = ($acc['s'][$ident][1] ?? 0) + 1;
            }
        }
        if (!$live) {
            $this->FlushArchive($acc);
            $acc = [];
        }
        $this->WriteJson('Acc', $acc);
    }

    private function FlushArchive(array $acc): void
    {
        $serien = array_flip($this->ReadJson('Serien'));
        foreach ($acc['s'] ?? [] as $ident => [$sum, $n]) {
            if ($n > 0 && isset($serien[$ident])) {
                $this->SetValue($ident, round($sum / $n, 2));
            }
        }
    }

    /** Verlauf für ein Popup aus dem Archiv holen und an die Kachel schicken */
    private function SendHistory(array $q): void
    {
        $req = (int) ($q['req'] ?? 0);
        $karte = (string) ($q['karte'] ?? 'verlauf');
        $zr = (string) ($q['zeitraum'] ?? '24h');
        if (!isset(self::CARDS[$karte]) || !isset(self::RANGES[$zr])) {
            return;
        }
        if ($zr === '30d' && $this->ReadPropertyInteger('MaxRange') < 30) {
            $zr = '7d';
        }

        $antwort = ['typ' => 'verlauf', 'req' => $req, 'karte' => $karte, 'zeitraum' => $zr];
        $ac = $this->ArchiveID();
        if (!$this->ReadPropertyBoolean('Archive') || $ac === 0 || !function_exists('AC_GetAggregatedValues')) {
            $antwort['fehler'] = 'Archiv nicht verfügbar';
            $this->SendTile($antwort);
            return;
        }

        $key = 'Cache_' . $karte . '_' . $zr;
        $cache = $this->ReadJson($key);
        if (isset($cache['t']) && time() - $cache['t'] < self::CACHE_SECONDS) {
            $this->SendTile($antwort + $cache['d']);
            return;
        }

        [$span, $level] = self::RANGES[$zr];
        $ende = time();
        $start = $ende - $span;
        $serien = [];
        $stats = [];
        $seit = null;
        $vorhanden = array_flip($this->ReadJson('Serien'));
        foreach (self::CARDS[$karte] as $ident) {
            if (!isset($vorhanden[$ident])) {
                continue;
            }
            $vid = $this->GetIDForIdent($ident);
            $rows = @AC_GetAggregatedValues($ac, $vid, $level, $start, $ende, 0);
            if (!is_array($rows) || count($rows) === 0) {
                $serien[$ident] = [];
                continue;
            }
            $rows = array_reverse($rows);   // Archiv liefert neueste zuerst
            $pkt = [];
            $mn = INF;
            $mx = -INF;
            $sum = 0.0;
            $dur = 0.0;
            foreach ($rows as $r) {
                $pkt[] = [(int) $r['TimeStamp'], round((float) $r['Avg'], 2), round((float) $r['Min'], 2), round((float) $r['Max'], 2)];
                $mn = min($mn, (float) $r['Min']);
                $mx = max($mx, (float) $r['Max']);
                $d = max(1, (int) ($r['Duration'] ?? 1));
                $sum += (float) $r['Avg'] * $d;
                $dur += $d;
            }
            $serien[$ident] = $pkt;
            $stats[$ident] = [round($mn, 2), round($sum / $dur, 2), round($mx, 2)];
            $seit = $seit === null ? $pkt[0][0] : min($seit, $pkt[0][0]);
        }

        $daten = ['start' => $start, 'ende' => $ende, 'level' => $level, 'serien' => $serien, 'stats' => $stats, 'seit' => $seit];

        // abgelaufene Zwischenspeicher freigeben, damit kein Arbeitsspeicher liegen bleibt
        $keys = $this->ReadJson('CacheKeys');
        foreach ($keys as $k => $t) {
            if (time() - $t >= self::CACHE_SECONDS || $k === $key) {
                $this->SetBuffer($k, '');
                unset($keys[$k]);
            }
        }
        $keys[$key] = time();
        $this->WriteJson('CacheKeys', $keys);
        $this->WriteJson($key, ['t' => time(), 'd' => $daten]);
        $this->SendTile($antwort + $daten);
    }

    private function SendTile(array $msg): void
    {
        if (method_exists($this, 'UpdateVisualizationValue')) {
            $this->UpdateVisualizationValue(json_encode($msg, JSON_UNESCAPED_UNICODE));
        }
    }

    // ============================================
    // 6. EIGENMESSUNG
    // ============================================

    /** Je Minute: [Anzahl, Summe ms, Max ms, Anzahl live, Bytes zuletzt] */
    private function SelfStat(string $buffer, float $ms, bool $live, int $bytes): void
    {
        $st = $this->ReadJson($buffer);
        $min = (string) intdiv(time(), 60);
        $e = $st[$min] ?? [0, 0.0, 0.0, 0, 0];
        $e[0]++;
        $e[1] = round($e[1] + $ms, 3);
        $e[2] = round(max($e[2], $ms), 3);
        $e[3] += $live ? 1 : 0;
        if ($bytes > 0) {
            $e[4] = $bytes;
        }
        $st[$min] = $e;
        $grenze = intdiv(time(), 60) - 60;
        foreach (array_keys($st) as $k) {
            if ((int) $k <= $grenze) {
                unset($st[$k]);
            }
        }
        $this->WriteJson($buffer, $st);
    }

    private function SelfSummary(bool $live, float $msJetzt): array
    {
        $u = $this->ReadJson('SelfU');
        $sm = $this->ReadJson('SelfS');
        $n = 0;
        $sum = 0.0;
        $max = $msJetzt;
        $nLive = 0;
        $bytes = 0;
        ksort($u);
        foreach ($u as $e) {
            $n += $e[0];
            $sum += $e[1];
            $max = max($max, $e[2]);
            $nLive += $e[3];
            if ($e[4] > 0) {
                $bytes = $e[4];
            }
        }
        $sN = 0;
        $sSum = 0.0;
        foreach ($sm as $e) {
            $sN += $e[0];
            $sSum += $e[1];
        }
        return [
            'modus'   => $live ? 'live' : 'ruhe',
            'n'       => $n,
            'nLive'   => $nLive,
            'ms'      => $n > 0 ? round($sum / $n, 2) : round($msJetzt, 2),
            'msMax'   => round($max, 2),
            'summe'   => round(($sum + $sSum) / 1000, 3),
            'proben'  => $sN,
            'bytes'   => $bytes,
            'archiv'  => count($this->ReadJson('Serien')),
        ];
    }

    // ============================================
    // 7. HILFSFUNKTIONEN
    // ============================================

    private function ReadJson(string $name): array
    {
        $v = json_decode($this->GetBuffer($name), true);
        return is_array($v) ? $v : [];
    }

    private function WriteJson(string $name, array $v): void
    {
        $this->SetBuffer($name, json_encode($v, JSON_UNESCAPED_UNICODE));
    }

    private function CreateProfiles(): void
    {
        $p = [
            'SYSD.Prozent' => [1, ' %', 0, 100],
            'SYSD.MB'      => [0, ' MB', 0, 0],
            'SYSD.Anzahl'  => [1, '', 0, 0],
            'SYSD.Grad'    => [1, ' °C', 0, 100],
        ];
        foreach ($p as $name => [$digits, $suffix, $min, $max]) {
            if (!IPS_VariableProfileExists($name)) {
                IPS_CreateVariableProfile($name, 2);
                IPS_SetVariableProfileDigits($name, $digits);
                IPS_SetVariableProfileText($name, '', $suffix);
                IPS_SetVariableProfileValues($name, $min, $max, 0);
            }
        }
    }

    /** Faktor für schmale Bildschirme (Handy), 0,5 bis 1 */
    private function MobileScale(): float
    {
        return round(max(50, min(100, $this->ReadPropertyInteger('MobileScale'))) / 100, 2);
    }

    private static function R(?float $v, int $d = 1): ?float
    {
        return $v === null ? null : round($v, $d);
    }

    private static function N(float $v, int $d = 0): string
    {
        return number_format($v, $d, ',', '.');
    }

    private static function FontFiles(string $dir): array
    {
        // verwendet werden nur 400, 600 und 700 (Medium wird nicht eingebettet)
        $cuts = [400 => 'Poppins-Regular', 600 => 'Poppins-SemiBold', 700 => 'Poppins-Bold'];
        $found = [];
        foreach ($cuts as $weight => $base) {
            foreach (['woff2', 'woff', 'ttf'] as $ext) {
                if (is_file($dir . $base . '.' . $ext)) {
                    $found[$weight] = $base . '.' . $ext;
                    break;
                }
            }
        }
        return $found;
    }

    /**
     * Schrift wie beim KompressorMonitor: Verweis auf webfront/user/fonts (URL /user/fonts/).
     * Der Browser lädt die Dateien einmal und hält sie im Cache; die Kachel selbst bleibt klein.
     */
    private function FontCss(): string
    {
        $mode = $this->ReadPropertyString('Font');
        if ($mode === 'google') {
            return "<style>@import url('https://fonts.googleapis.com/css2?family=Poppins:wght@400;600;700&display=swap');</style>";
        }
        if ($mode !== 'lokal') {
            return '';
        }
        $s = json_decode($this->GetBuffer('Static'), true);
        $files = $s['fonts'] ?? [];
        if (!$files) {
            return '';
        }
        $fmt = ['ttf' => 'truetype', 'woff2' => 'woff2', 'woff' => 'woff'];
        $css = '';
        foreach ($files as $weight => $file) {
            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            $base = pathinfo($file, PATHINFO_FILENAME);
            $css .= "@font-face{font-family:'Poppins';font-style:normal;font-weight:$weight;font-display:block;"
                . "src:local('" . str_replace('-', ' ', $base) . "'),local('$base'),"
                . "url('/user/fonts/" . rawurlencode($file) . "') format('" . $fmt[$ext] . "');}\n";
        }
        return '<style>' . $css . '</style>';
    }
}
