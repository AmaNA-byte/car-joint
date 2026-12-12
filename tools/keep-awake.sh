#!/bin/sh
# Keeps the free Render site awake: Render puts free services to sleep after 15 minutes without
# visitors, and the next visit then waits 30-60 s. This pings the site's health page.
#
#   Run once:            sh tools/keep-awake.sh
#   Every 10 minutes:    sh tools/keep-awake.sh --install     (uses macOS launchd; runs while the Mac is on)
#   Stop:                sh tools/keep-awake.sh --uninstall
#
# For a pinger that works even when this Mac is off, use a free monitor such as cron-job.org or
# UptimeRobot pointed at the same URL every 10 minutes (see README).
URL="${CARJOINT_URL:-https://carjoint.onrender.com/health.php}"
LABEL="com.carjoint.keepawake"
PLIST="$HOME/Library/LaunchAgents/$LABEL.plist"
LOG="$HOME/Library/Logs/carjoint-keepawake.log"

case "$1" in
  --install)
    SCRIPT="$(cd "$(dirname "$0")" && pwd)/$(basename "$0")"
    mkdir -p "$HOME/Library/LaunchAgents" "$HOME/Library/Logs"
    cat > "$PLIST" <<PL
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0"><dict>
  <key>Label</key><string>$LABEL</string>
  <key>ProgramArguments</key><array><string>/bin/sh</string><string>$SCRIPT</string></array>
  <key>StartInterval</key><integer>600</integer>
  <key>RunAtLoad</key><true/>
</dict></plist>
PL
    launchctl bootout "gui/$(id -u)/$LABEL" 2>/dev/null
    launchctl bootstrap "gui/$(id -u)" "$PLIST" && echo "Installed: pinging $URL every 10 minutes (log: $LOG)"
    ;;
  --uninstall)
    launchctl bootout "gui/$(id -u)/$LABEL" 2>/dev/null; rm -f "$PLIST"; echo "Removed"
    ;;
  *)
    RESULT=$(curl -s -m 90 -o /dev/null -w '%{http_code} %{time_total}s' "$URL")
    echo "$(date '+%Y-%m-%d %H:%M') $RESULT" >> "$LOG"
    # keep the log short
    tail -n 500 "$LOG" > "$LOG.tmp" 2>/dev/null && mv "$LOG.tmp" "$LOG"
    echo "$RESULT"
    ;;
esac
