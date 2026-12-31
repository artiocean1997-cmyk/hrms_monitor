!macro customInit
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

  # Remove the old Ocean install BEFORE copying AONExperts.
  # The old uninstaller shares this app id, and Windows reuses the old
  # install folder. Cleaning that folder after copy deletes AONExperts.exe
  # and leaves a broken shortcut.
  IfFileExists "$PROGRAMFILES64\Ocean HRMS Monitor\Uninstall Ocean HRMS Monitor.exe" 0 +2
    ExecWait '"$PROGRAMFILES64\Ocean HRMS Monitor\Uninstall Ocean HRMS Monitor.exe" /S /allusers'
  IfFileExists "$PROGRAMFILES\Ocean HRMS Monitor\Uninstall Ocean HRMS Monitor.exe" 0 +2
    ExecWait '"$PROGRAMFILES\Ocean HRMS Monitor\Uninstall Ocean HRMS Monitor.exe" /S /allusers'
  IfFileExists "$LOCALAPPDATA\Programs\Ocean HRMS Monitor\Uninstall Ocean HRMS Monitor.exe" 0 +2
    ExecWait '"$LOCALAPPDATA\Programs\Ocean HRMS Monitor\Uninstall Ocean HRMS Monitor.exe" /S'

  RMDir /r "$PROGRAMFILES64\Ocean HRMS Monitor"
  RMDir /r "$PROGRAMFILES\Ocean HRMS Monitor"
  RMDir /r "$LOCALAPPDATA\Programs\Ocean HRMS Monitor"

  StrCmp $INSTDIR "$PROGRAMFILES64\Ocean HRMS Monitor" 0 +2
    StrCpy $INSTDIR "$PROGRAMFILES64\${APP_FILENAME}"
  StrCmp $INSTDIR "$PROGRAMFILES\Ocean HRMS Monitor" 0 +2
    StrCpy $INSTDIR "$PROGRAMFILES\${APP_FILENAME}"
  StrCmp $INSTDIR "$LOCALAPPDATA\Programs\Ocean HRMS Monitor" 0 +2
    StrCpy $INSTDIR "$LOCALAPPDATA\Programs\${APP_FILENAME}"

  !ifdef INSTALL_MODE_PER_ALL_USERS
    SetShellVarContext all
  !else
    SetShellVarContext current
  !endif
  SetOutPath $INSTDIR
!macroend

!macro customInstall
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

  StrCpy $appExe "$INSTDIR\${APP_EXECUTABLE_FILENAME}"
  ${If} ${FileExists} "$appExe"
    CreateShortCut "$DESKTOP\${SHORTCUT_NAME}.lnk" "$appExe" "" "$appExe" 0 "" "" "${APP_DESCRIPTION}"
    CreateShortCut "$SMPROGRAMS\${SHORTCUT_NAME}.lnk" "$appExe" "" "$appExe" 0 "" "" "${APP_DESCRIPTION}"
    StrCpy $newDesktopLink "$DESKTOP\${SHORTCUT_NAME}.lnk"
    StrCpy $newStartMenuLink "$SMPROGRAMS\${SHORTCUT_NAME}.lnk"
    StrCpy $launchLink "$appExe"
  ${Else}
    MessageBox MB_OK|MB_ICONSTOP "${PRODUCT_NAME} was installed, but $appExe is missing. Run Setup again as Administrator."
  ${EndIf}

  !ifdef INSTALL_MODE_PER_ALL_USERS
    SetShellVarContext all
  !else
    SetShellVarContext current
  !endif
!macroend
