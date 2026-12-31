!macro customInstall
  nsExec::ExecToLog 'taskkill /F /T /IM "Ocean HRMS Monitor.exe"'
  nsExec::ExecToLog 'taskkill /F /T /IM "Ocean HRMS.exe"'
  Sleep 800

  DeleteRegValue HKCU "Software\Microsoft\Windows\CurrentVersion\Run" "electron.app.Electron"
  DeleteRegValue HKLM "Software\Microsoft\Windows\CurrentVersion\Run" "electron.app.Electron"

  Delete "$DESKTOP\Ocean HRMS Monitor.lnk"
  Delete "$SMPROGRAMS\Ocean HRMS Monitor.lnk"
  Delete "$DESKTOP\Ocean HRMS.lnk"
  Delete "$SMPROGRAMS\Ocean HRMS.lnk"

  SetShellVarContext all
  Delete "$DESKTOP\Ocean HRMS Monitor.lnk"
  Delete "$SMPROGRAMS\Ocean HRMS Monitor.lnk"
  Delete "$DESKTOP\Ocean HRMS.lnk"
  Delete "$SMPROGRAMS\Ocean HRMS.lnk"
  SetShellVarContext current

  IfFileExists "$PROGRAMFILES64\Ocean HRMS Monitor\Uninstall Ocean HRMS Monitor.exe" 0 +3
    ExecWait '"$PROGRAMFILES64\Ocean HRMS Monitor\Uninstall Ocean HRMS Monitor.exe" /S /allusers'
    Goto oldOceanRemoved
  IfFileExists "$PROGRAMFILES\Ocean HRMS Monitor\Uninstall Ocean HRMS Monitor.exe" 0 +3
    ExecWait '"$PROGRAMFILES\Ocean HRMS Monitor\Uninstall Ocean HRMS Monitor.exe" /S /allusers'
    Goto oldOceanRemoved
  IfFileExists "$LOCALAPPDATA\Programs\Ocean HRMS Monitor\Uninstall Ocean HRMS Monitor.exe" 0 +2
    ExecWait '"$LOCALAPPDATA\Programs\Ocean HRMS Monitor\Uninstall Ocean HRMS Monitor.exe" /S'

  oldOceanRemoved:
  RMDir /r "$PROGRAMFILES64\Ocean HRMS Monitor"
  RMDir /r "$PROGRAMFILES\Ocean HRMS Monitor"
  RMDir /r "$LOCALAPPDATA\Programs\Ocean HRMS Monitor"
!macroend
