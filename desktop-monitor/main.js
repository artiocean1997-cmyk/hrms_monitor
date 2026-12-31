const { app, BrowserWindow, Tray, Menu, desktopCapturer, screen, ipcMain, powerMonitor, nativeImage, session, shell } = require('electron');
const path = require('path');
const fs = require('fs');
const os = require('os');
const crypto = require('crypto');
const { execFile } = require('child_process');

const CONFIG_FILE = path.join(app.getPath('userData'), 'config.json');
const QUEUE_DIR = path.join(app.getPath('userData'), 'encrypted-queue');
const LOG_FILE = path.join(app.getPath('userData'), 'monitor.log');

function logLine(message) {
  try {
    fs.appendFileSync(LOG_FILE, `[${new Date().toISOString()}] ${message}\n`);
  } catch (_) { }
}

let mainWindow = null;
let tray = null;
let heartbeatTimer = null;
let captureTimer = null;
let retryTimer = null;
let activityTimer = null;
let isSuspended = false;
let currentActivity = null;
let pendingActivities = [];

const SESSION_PARTITION = 'persist:ocean-hrms';
let pairInFlight = false;
let heartbeatAuthRetry = false;

let state = {
  serverUrl: '',
  token: '',
  deviceId: null,
  deviceUuid: '',
  employee: null,
  hasConsent: true,
  shouldMonitor: false,
  sessionStatus: 'waiting_for_punch_in',
  intervalMinutes: 5,
  firstCaptureDueAt: null,
  lastCaptureAt: null,
  queuedCount: 0,
  lastError: null,
};

function ensureDirs() {
  if (!fs.existsSync(QUEUE_DIR)) fs.mkdirSync(QUEUE_DIR, { recursive: true });
}

function getOrCreateDeviceUuid() {
  if (state.deviceUuid) return state.deviceUuid;
  return crypto.createHash('sha256').update(os.hostname() + '|' + os.platform() + '|' + os.arch()).digest('hex').slice(0, 32);
}

function normalizeServerUrl(url) {
  return String(url || '').trim().replace(/\/+$/, '');
}

function readBundledConfig() {
  try {
    const bundled = path.join(__dirname, 'default-config.json');
    if (fs.existsSync(bundled)) {
      return JSON.parse(fs.readFileSync(bundled, 'utf8'));
    }
  } catch (_) { }
  return {};
}

const BUNDLED_CONFIG = readBundledConfig();
const DEFAULT_SERVER_URL = normalizeServerUrl(BUNDLED_CONFIG.serverUrl);
const COMPANY_NAME = String(BUNDLED_CONFIG.companyName || '').trim() || 'HRMS';

function isLocalServerUrl(url) {
  return /^https?:\/\/(localhost|127\.0\.0\.1)(:\d+)?(\/|$)/i.test(normalizeServerUrl(url));
}

function loadBundledDefault() {
  if (DEFAULT_SERVER_URL) state.serverUrl = DEFAULT_SERVER_URL;
}

function loadConfig() {
  loadBundledDefault();
  const bundledUrl = state.serverUrl || DEFAULT_SERVER_URL;
  try {
    if (fs.existsSync(CONFIG_FILE)) {
      const saved = JSON.parse(fs.readFileSync(CONFIG_FILE, 'utf8'));
      state = { ...state, ...saved };
    }
  } catch (_) { }
  state.serverUrl = normalizeServerUrl(state.serverUrl);
  // Old employee installs saved localhost. Point them at the live HRMS URL.
  if (!state.serverUrl || (isLocalServerUrl(state.serverUrl) && bundledUrl && !isLocalServerUrl(bundledUrl))) {
    state.serverUrl = bundledUrl || DEFAULT_SERVER_URL;
    state.token = '';
    state.deviceId = null;
    state.employee = null;
    saveConfig();
  }
  if (!state.serverUrl) state.serverUrl = DEFAULT_SERVER_URL;
  state.deviceUuid = getOrCreateDeviceUuid();
}

function saveConfig() {
  const toSave = {
    serverUrl: state.serverUrl,
    token: state.token,
    deviceId: state.deviceId,
    deviceUuid: state.deviceUuid,
    employee: state.employee,
    hasConsent: state.hasConsent,
  };
  fs.writeFileSync(CONFIG_FILE, JSON.stringify(toSave, null, 2));
}

function getEncryptionKey() {
  const secret = (state.token || state.deviceUuid || 'ocean-hrms-default-key').padEnd(32, '0');
  return crypto.createHash('sha256').update(secret).digest();
}

function encryptAndQueue(buffer, meta) {
  ensureDirs();
  const iv = crypto.randomBytes(12);
  const cipher = crypto.createCipheriv('aes-256-gcm', getEncryptionKey(), iv);
  const encrypted = Buffer.concat([cipher.update(buffer), cipher.final()]);
  const tag = cipher.getAuthTag();
  const id = `${Date.now()}_${crypto.randomBytes(4).toString('hex')}`;
  fs.writeFileSync(path.join(QUEUE_DIR, `${id}.enc`), Buffer.concat([iv, tag, encrypted]));
  fs.writeFileSync(path.join(QUEUE_DIR, `${id}.json`), JSON.stringify(meta));
  updateQueueCount();
}

function decryptQueueItem(id) {
  const raw = fs.readFileSync(path.join(QUEUE_DIR, `${id}.enc`));
  const iv = raw.subarray(0, 12);
  const tag = raw.subarray(12, 28);
  const data = raw.subarray(28);
  const decipher = crypto.createDecipheriv('aes-256-gcm', getEncryptionKey(), iv);
  decipher.setAuthTag(tag);
  return Buffer.concat([decipher.update(data), decipher.final()]);
}

function updateQueueCount() {
  ensureDirs();
  state.queuedCount = fs.readdirSync(QUEUE_DIR).filter((f) => f.endsWith('.enc')).length;
  broadcastState();
}

function hrmsSession() {
  return session.fromPartition(SESSION_PARTITION);
}

function serverBase() {
  return normalizeServerUrl(state.serverUrl || DEFAULT_SERVER_URL);
}

function loginUrl() {
  return serverBase() + '/login?monitor=1';
}

function isSameServer(url) {
  try {
    return new URL(url).origin === new URL(serverBase()).origin;
  } catch (_) {
    return false;
  }
}

function statusLabel() {
  if (!state.token) return 'Login required';
  if (state.lastError) return 'Error';
  if (state.shouldMonitor) return 'Monitoring Active';
  return 'Waiting for Punch In';
}

function updateWindowChrome() {
  const label = statusLabel();
  const capture = state.lastCaptureAt ? ` · Last capture ${state.lastCaptureAt}` : '';
  const title = `${COMPANY_NAME} · ${label}${capture}`;
  if (mainWindow && !mainWindow.isDestroyed()) {
    mainWindow.setTitle(title);
  }
  if (tray) {
    tray.setToolTip(`${COMPANY_NAME} · ${label}`);
  }
}

function broadcastState() {
  if (mainWindow && !mainWindow.isDestroyed()) {
    mainWindow.webContents.send('state-updated', state);
  }
  updateWindowChrome();
}

async function sessionFetch(url, options = {}) {
  const ses = hrmsSession();
  if (typeof ses.fetch === 'function') {
    return ses.fetch(url, options);
  }
  const cookies = await ses.cookies.get({ url });
  const headers = { ...(options.headers || {}) };
  if (cookies.length) {
    headers.Cookie = cookies.map((c) => `${c.name}=${c.value}`).join('; ');
  }
  return fetch(url, { ...options, headers });
}

async function pairFromSession() {
  if (!state.serverUrl || pairInFlight) return false;
  pairInFlight = true;
  try {
    const res = await sessionFetch(serverBase() + '/api/monitoring/pair-session', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
      body: JSON.stringify({
        device_uuid: state.deviceUuid,
        device_name: os.hostname(),
        platform: os.platform(),
        os_version: os.release(),
        app_version: app.getVersion(),
        token: state.token || '',
      }),
    });
    const data = await res.json().catch(() => ({}));
    if (res.status === 401 || res.status === 403 || res.status === 404) {
      if (res.status === 404) {
        logLine('pair-session endpoint missing on server');
      }
      return false;
    }
    if (!res.ok) {
      throw new Error(data.message || `HTTP ${res.status}`);
    }
    if (data.token) state.token = data.token;
    state.deviceId = data.device_id;
    state.employee = data.employee;
    state.intervalMinutes = data.interval_minutes || 5;
    state.hasConsent = !!data.has_consent;
    state.lastError = null;
    saveConfig();
    logLine('paired from login session for ' + (data.employee?.name || 'employee'));
    return true;
  } catch (err) {
    state.lastError = err.message;
    logLine('pair-session: ' + err.message);
    return false;
  } finally {
    pairInFlight = false;
  }
}

function loadHrms() {
  if (!mainWindow || mainWindow.isDestroyed()) return;
  mainWindow.loadURL(loginUrl()).catch((err) => {
    logLine('load hrms failed: ' + err.message);
    mainWindow.loadFile('offline.html');
  });
}

async function apiFetch(endpoint, options = {}) {
  if (!state.serverUrl) throw new Error('Server URL not configured');
  const url = state.serverUrl.replace(/\/+$/, '') + endpoint;
  const headers = { ...(options.headers || {}) };
  if (state.token) {
    headers['Authorization'] = `Bearer ${state.token}`;
    headers['X-Device-Token'] = state.token;
  }
  const res = await fetch(url, { ...options, headers });
  const data = await res.json().catch(() => ({}));
  if (!res.ok) {
    const err = new Error(data.message || `HTTP ${res.status}`);
    err.status = res.status;
    throw err;
  }
  return data;
}

async function syncStatusAndHeartbeat() {
  if (!state.serverUrl) return;
  try {
    if (!state.token) {
      await pairFromSession();
    }
    if (!state.token) {
      state.shouldMonitor = false;
      state.sessionStatus = 'waiting_for_punch_in';
      broadcastState();
      return;
    }

    const idleSec = powerMonitor.getSystemIdleTime();
    const activityPercent = idleSec < 60 ? 100 : Math.max(0, Math.round(100 - (idleSec / 300) * 100));
    const res = await apiFetch('/api/monitoring/heartbeat', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ activity_percent: activityPercent }),
    });
    const prevInterval = state.intervalMinutes;
    state.shouldMonitor = !!res.should_monitor;
    state.sessionStatus = res.session_status || res.status || 'stopped';
    state.intervalMinutes = res.interval_minutes || 5;
    state.lastError = null;
    heartbeatAuthRetry = false;

    if (!state.shouldMonitor) {
      stopCaptureLoop();
      flushCurrentActivity();
    } else {
      if (!captureTimer || prevInterval !== state.intervalMinutes) {
        const statusRes = await apiFetch('/api/monitoring/status');
        state.firstCaptureDueAt = statusRes.session?.first_capture_due_at || null;
        scheduleCaptureLoop();
      }
      if (currentActivity) {
        const snapshot = { ...currentActivity };
        flushCurrentActivity();
        const now = new Date();
        const pad = (n) => String(n).padStart(2, '0');
        currentActivity = {
          app_name: snapshot.app_name,
          title: snapshot.title,
          description: snapshot.description,
          started_at: `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())} ${pad(now.getHours())}:${pad(now.getMinutes())}:${pad(now.getSeconds())}`,
          startedMs: Date.now(),
        };
      }
    }

    if (pendingActivities.length > 0 && state.token) {
      const batch = pendingActivities.splice(0, 50);
      try {
        await apiFetch('/api/monitoring/activities', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ activities: batch }),
        });
      } catch {
        pendingActivities.unshift(...batch);
      }
    }
  } catch (err) {
    state.lastError = err.message;
    if (err.status === 401 && !heartbeatAuthRetry) {
      state.token = '';
      state.shouldMonitor = false;
      saveConfig();
      stopCaptureLoop();
      await pairFromSession();
      if (state.token) {
        heartbeatAuthRetry = true;
        await syncStatusAndHeartbeat();
        heartbeatAuthRetry = false;
        return;
      }
    }
    heartbeatAuthRetry = false;
  }
  broadcastState();
}

function scheduleCaptureLoop() {
  stopCaptureLoop();
  if (!state.shouldMonitor || isSuspended) return;

  const intervalMs = Math.max(1, state.intervalMinutes) * 60 * 1000;
  let initialDelay = intervalMs;
  if (state.firstCaptureDueAt) {
    const dueMs = new Date(state.firstCaptureDueAt.replace(' ', 'T') + '+05:30').getTime();
    const diff = dueMs - Date.now();
    initialDelay = diff > 0 ? diff : 1000;
  }

  captureTimer = setTimeout(async () => {
    await captureAllMonitors();
    captureTimer = setInterval(captureAllMonitors, intervalMs);
  }, initialDelay);
}

function stopCaptureLoop() {
  if (captureTimer) {
    clearTimeout(captureTimer);
    clearInterval(captureTimer);
    captureTimer = null;
  }
}

async function captureAllMonitors() {
  if (!state.shouldMonitor || isSuspended) return;
  try {
    const displays = screen.getAllDisplays();
    const sources = await desktopCapturer.getSources({
      types: ['screen'],
      thumbnailSize: { width: 1920, height: 1080 },
    });

    const idleSec = powerMonitor.getSystemIdleTime();
    const activityPercent = idleSec < 60 ? 100 : Math.max(0, Math.round(100 - (idleSec / 300) * 100));
    const capturedAt = new Date().toISOString();

    for (let i = 0; i < sources.length; i++) {
      const pngBuffer = sources[i].thumbnail.toPNG();
      const disp = displays[i] || displays[0];
      const meta = {
        monitor_index: i,
        monitor_label: sources[i].name || `Monitor ${i + 1}`,
        screen_width: disp?.size?.width || 1920,
        screen_height: disp?.size?.height || 1080,
        activity_percent: activityPercent,
        captured_at: capturedAt,
      };
      encryptAndQueue(pngBuffer, meta);
    }
    state.lastCaptureAt = new Date().toLocaleTimeString();
    await flushUploadQueue();
  } catch (err) {
    state.lastError = 'Capture error: ' + err.message;
  }
  broadcastState();
}

async function flushUploadQueue() {
  ensureDirs();
  const files = fs.readdirSync(QUEUE_DIR).filter((f) => f.endsWith('.enc')).sort();
  for (const file of files) {
    const id = file.replace('.enc', '');
    try {
      const meta = JSON.parse(fs.readFileSync(path.join(QUEUE_DIR, `${id}.json`), 'utf8'));
      const buf = decryptQueueItem(id);
      const form = new FormData();
      form.append('screenshot', new Blob([buf], { type: 'image/png' }), `${id}.png`);
      Object.entries(meta).forEach(([k, v]) => form.append(k, String(v)));

      await apiFetch('/api/monitoring/upload', { method: 'POST', body: form });
      fs.unlinkSync(path.join(QUEUE_DIR, `${id}.enc`));
      fs.unlinkSync(path.join(QUEUE_DIR, `${id}.json`));
    } catch (err) {
      if (err.status === 403 || err.status === 401) {
        // Attendance closed or unauthorized: discard invalid queued item
        fs.unlinkSync(path.join(QUEUE_DIR, `${id}.enc`));
        fs.unlinkSync(path.join(QUEUE_DIR, `${id}.json`));
      } else {
        break; // Network/server error: retry later
      }
    }
  }
  updateQueueCount();
}

function clearLegacyOceanLoginItem() {
  execFile('reg', ['query', 'HKCU\\Software\\Microsoft\\Windows\\CurrentVersion\\Run', '/v', 'electron.app.Electron'], { timeout: 5000, encoding: 'utf8' }, (err, stdout) => {
    if (err || !/Ocean HRMS Monitor/i.test(String(stdout || ''))) return;
    execFile('reg', ['delete', 'HKCU\\Software\\Microsoft\\Windows\\CurrentVersion\\Run', '/v', 'electron.app.Electron', '/f'], { timeout: 5000 }, () => { });
  });
}

function appIcon() {
  const iconPath = path.join(__dirname, 'icon.png');
  if (fs.existsSync(iconPath)) {
    return nativeImage.createFromPath(iconPath);
  }
  return nativeImage.createEmpty();
}

function createWindow() {
  mainWindow = new BrowserWindow({
    width: 1280,
    height: 860,
    minWidth: 960,
    minHeight: 680,
    show: true,
    resizable: true,
    autoHideMenuBar: true,
    title: COMPANY_NAME,
    icon: appIcon(),
    webPreferences: {
      partition: SESSION_PARTITION,
      contextIsolation: true,
      nodeIntegration: false,
      sandbox: true,
    },
  });
  const ua = mainWindow.webContents.getUserAgent();
  if (!ua.includes('OceanHRMSMonitor')) {
    mainWindow.webContents.setUserAgent(ua + ' OceanHRMSMonitor');
  }
  mainWindow.webContents.setWindowOpenHandler(({ url }) => {
    if (isSameServer(url)) {
      mainWindow.loadURL(url);
    } else if (/^https?:/i.test(url)) {
      shell.openExternal(url);
    }
    return { action: 'deny' };
  });
  mainWindow.webContents.on('will-navigate', (e, url) => {
    if (url.startsWith('file:') && url.includes('offline.html') && url.includes('retry=1')) {
      e.preventDefault();
      loadHrms();
      return;
    }
    if (url.startsWith('file:')) return;
    if (!isSameServer(url)) {
      e.preventDefault();
      if (/^https?:/i.test(url)) shell.openExternal(url);
    }
  });
  mainWindow.on('page-title-updated', (event) => {
    event.preventDefault();
    updateWindowChrome();
  });
  mainWindow.webContents.on('did-finish-load', async () => {
    const current = mainWindow.webContents.getURL();
    if (current.includes('/employee') || current.includes('/change-password')) {
      await pairFromSession();
      await syncStatusAndHeartbeat();
    }
    updateWindowChrome();
  });
  mainWindow.webContents.on('did-navigate-in-page', async () => {
    await syncStatusAndHeartbeat();
  });
  mainWindow.webContents.on('did-fail-load', (_e, code, desc, url, isMainFrame) => {
    if (!isMainFrame || code === -3) return;
    logLine(`did-fail-load ${code} ${desc} ${url}`);
    if (!String(url).startsWith('file:')) {
      mainWindow.loadFile('offline.html');
    }
  });
  loadHrms();
  mainWindow.on('close', (e) => {
    if (!app.isQuiting) {
      e.preventDefault();
      mainWindow.hide();
      logLine('window hidden to tray');
    }
  });
  mainWindow.on('closed', () => {
    logLine('window closed');
    mainWindow = null;
  });
  logLine('window created');
}

function showMonitorWindow() {
  if (!mainWindow || mainWindow.isDestroyed()) {
    createWindow();
  }
  mainWindow.show();
  mainWindow.focus();
}

function createTray() {
  try {
    const image = appIcon();
    const trayImage = image.isEmpty() ? nativeImage.createEmpty() : image.resize({ width: 16, height: 16 });
    tray = new Tray(trayImage);
    tray.setToolTip(`${COMPANY_NAME} is running`);
    tray.setContextMenu(Menu.buildFromTemplate([
      { label: `Open ${COMPANY_NAME}`, click: () => showMonitorWindow() },
      { label: 'Reload', click: () => { if (mainWindow && !mainWindow.isDestroyed()) loadHrms(); else showMonitorWindow(); } },
      { type: 'separator' },
      { label: 'Quit', click: () => { app.isQuiting = true; app.quit(); } },
    ]));
    tray.on('double-click', () => showMonitorWindow());
    logLine('tray created');
  } catch (err) {
    logLine('tray error: ' + err.message);
  }
}

if (process.platform === 'win32') {
  app.setAppUserModelId('in.co.oceaninfotech.hrms.monitor');
}

const gotLock = app.requestSingleInstanceLock();
if (!gotLock) {
  app.quit();
} else {
  app.on('second-instance', () => {
    showMonitorWindow();
  });
}

app.whenReady().then(() => {
  if (!gotLock) return;
  logLine('app ready');
  Menu.setApplicationMenu(null);
  if (app.isPackaged && process.platform === 'win32') {
    clearLegacyOceanLoginItem();
    app.setLoginItemSettings({
      openAtLogin: true,
      path: process.execPath,
      name: COMPANY_NAME,
    });
  }
  loadConfig();
  ensureDirs();
  updateQueueCount();
  createWindow();
  createTray();
  app.on('window-all-closed', (e) => {
    if (!app.isQuiting) e.preventDefault();
  });

  powerMonitor.on('suspend', () => { isSuspended = true; stopCaptureLoop(); });
  powerMonitor.on('resume', () => { isSuspended = false; syncStatusAndHeartbeat(); });

  heartbeatTimer = setInterval(syncStatusAndHeartbeat, 10000);
  retryTimer = setInterval(flushUploadQueue, 60000);
  activityTimer = setInterval(sampleActiveWindow, 5000);
  syncStatusAndHeartbeat();
});

process.on('uncaughtException', (err) => {
  logLine('uncaughtException: ' + (err && err.stack ? err.stack : err));
});

function extractDescription(title, appName, url) {
  if (url) {
    const clean = String(url).trim();
    const m = clean.match(/^(?:https?:\/\/)?([^\/\s:?#]+)/i);
    if (m && m[1]) return m[1].toLowerCase();
    return clean.slice(0, 255);
  }
  const urlMatch = String(title || '').match(/https?:\/\/([^\/\s]+)/i);
  if (urlMatch && urlMatch[1]) return urlMatch[1].toLowerCase();
  const domainMatch = String(title || '').match(/\b([a-z0-9-]+\.(?:com|in|org|net|io|co|dev|ai))\b/i);
  if (domainMatch && domainMatch[1]) return domainMatch[1].toLowerCase();
  return appName || 'Desktop App';
}

function flushCurrentActivity() {
  if (!currentActivity) return;
  const durationSec = Math.max(1, Math.round((Date.now() - currentActivity.startedMs) / 1000));
  pendingActivities.push({
    app_name: currentActivity.app_name,
    title: currentActivity.title,
    description: currentActivity.description,
    started_at: currentActivity.started_at,
    duration_seconds: durationSec,
  });
  currentActivity = null;
}

function getActiveWindowInfo() {
  return new Promise((resolve) => {
    if (process.platform !== 'win32') return resolve(null);
    const psScript = `
[Console]::OutputEncoding = [System.Text.Encoding]::UTF8
Add-Type @"
using System;
using System.Runtime.InteropServices;
public class WinApi {
  [DllImport("user32.dll")] public static extern IntPtr GetForegroundWindow();
  [DllImport("user32.dll")] public static extern uint GetWindowThreadProcessId(IntPtr hWnd, out uint lpdwProcessId);
}
"@
$hwnd = [WinApi]::GetForegroundWindow()
if ($hwnd -eq [IntPtr]::Zero) { exit 0 }
$pidOut = 0
[WinApi]::GetWindowThreadProcessId($hwnd, [ref]$pidOut) | Out-Null
$p = Get-Process -Id $pidOut -ErrorAction SilentlyContinue
if ($p) {
  $url = ""
  if ($p.ProcessName -in @("chrome", "msedge", "brave")) {
    try {
      Add-Type -AssemblyName UIAutomationClient, UIAutomationTypes
      $root = [System.Windows.Automation.AutomationElement]::FromHandle($hwnd)
      $cond = New-Object System.Windows.Automation.PropertyCondition([System.Windows.Automation.AutomationElement]::ControlTypeProperty, [System.Windows.Automation.ControlType]::Edit)
      $edits = $root.FindAll([System.Windows.Automation.TreeScope]::Descendants, $cond)
      foreach ($ed in $edits) {
        $vp = $null
        if ($ed.TryGetCurrentPattern([System.Windows.Automation.ValuePattern]::Pattern, [ref]$vp)) {
          $val = $vp.Current.Value
          if ($val -match "^(https?://|[a-zA-Z0-9.-]+\\.[a-zA-Z]{2,}|localhost)") {
            $url = $val
            break
          }
        }
      }
    } catch {}
  }
  [PSCustomObject]@{ app = $p.ProcessName; title = $p.MainWindowTitle; url = $url } | ConvertTo-Json -Compress
}
`;
    execFile('powershell.exe', ['-NoProfile', '-NonInteractive', '-Command', psScript], { timeout: 8000, encoding: 'utf8' }, (err, stdout) => {
      if (err || !stdout) return resolve(null);
      try {
        const data = JSON.parse(stdout.trim());
        if (data && (data.title || data.app)) {
          resolve({ app: String(data.app || ''), title: String(data.title || data.app || ''), url: String(data.url || '') });
        } else {
          resolve(null);
        }
      } catch {
        resolve(null);
      }
    });
  });
}

async function sampleActiveWindow() {
  if (!state.shouldMonitor || isSuspended) return;
  const info = await getActiveWindowInfo();
  if (!info || !info.title) return;

  const title = info.title.trim();
  const appName = info.app.trim();
  if (currentActivity && currentActivity.title === title && currentActivity.app_name === appName) {
    return;
  }

  flushCurrentActivity();
  const now = new Date();
  const pad = (n) => String(n).padStart(2, '0');
  const startedAt = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())} ${pad(now.getHours())}:${pad(now.getMinutes())}:${pad(now.getSeconds())}`;
  currentActivity = {
    app_name: appName,
    title,
    description: extractDescription(title, appName, info.url),
    started_at: startedAt,
    startedMs: Date.now(),
  };
}

ipcMain.handle('get-state', () => state);

ipcMain.handle('set-server-url', async (_e, serverUrl) => {
  const next = String(serverUrl || '').trim().replace(/\/+$/, '');
  if (!next) throw new Error('Server URL is required');
  state.serverUrl = next;
  state.token = '';
  state.deviceId = null;
  state.employee = null;
  state.shouldMonitor = false;
  saveConfig();
  stopCaptureLoop();
  await syncStatusAndHeartbeat();
  return state;
});

ipcMain.handle('pair-device', async (_e, { serverUrl, email, password }) => {
  state.serverUrl = serverUrl.trim();
  const payload = {
    email,
    identifier: email,
    passcode: password,
    device_uuid: state.deviceUuid,
    device_name: os.hostname(),
    platform: os.platform(),
    os_version: os.release(),
    app_version: app.getVersion(),
  };
  let res;
  try {
    res = await apiFetch('/api/monitoring/connect', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload),
    });
  } catch (err) {
    if (err.status !== 404) throw err;
    throw new Error('HRMS server needs the latest monitoring update before Connect Device can work.');
  }
  state.token = res.token;
  state.deviceId = res.device_id;
  state.employee = res.employee;
  state.intervalMinutes = res.interval_minutes || 5;
  state.hasConsent = !!res.has_consent;
  saveConfig();
  await syncStatusAndHeartbeat();
  return state;
});

ipcMain.handle('submit-consent', async (_e, accepted) => {
  await apiFetch('/api/monitoring/consent', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ accepted: !!accepted, consent_version: '1.0' }),
  });
  state.hasConsent = !!accepted;
  saveConfig();
  await syncStatusAndHeartbeat();
  return state;
});

ipcMain.handle('pause-monitoring', async () => {
  throw new Error('Pause monitoring is disabled.');
});

ipcMain.handle('resume-monitoring', async () => {
  await apiFetch('/api/monitoring/resume', { method: 'POST' });
  await syncStatusAndHeartbeat();
  return state;
});

ipcMain.handle('unpair-device', async () => {
  stopCaptureLoop();
  state.token = '';
  state.deviceId = null;
  state.employee = null;
  state.shouldMonitor = false;
  saveConfig();
  broadcastState();
  return state;
});
