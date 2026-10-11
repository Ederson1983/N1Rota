const { app, BrowserWindow, ipcMain } = require('electron')
const path = require('path')

// Fix app icon on Windows taskbar
if (process.platform === 'win32') {
  app.setAppUserModelId('Rota Livre')
}

let win

function createWindow() {
  win = new BrowserWindow({
    width: 1280,
    height: 840,
    minWidth: 960,
    minHeight: 640,
    frame: false,
    backgroundColor: '#0f1117',
    icon: path.join(__dirname, 'build', 'icon.ico'),
    webPreferences: {
      nodeIntegration: false,
      contextIsolation: true,
      preload: path.join(__dirname, 'preload.js')
    }
  })
  win.loadFile(path.join(__dirname, 'src', 'renderer', 'index.html'))
}

app.whenReady().then(createWindow)
app.on('window-all-closed', () => { if (process.platform !== 'darwin') app.quit() })

ipcMain.on('win:minimize', () => win && win.minimize())
ipcMain.on('win:maximize', () => win && (win.isMaximized() ? win.unmaximize() : win.maximize()))
ipcMain.on('win:close',    () => win && win.close())
