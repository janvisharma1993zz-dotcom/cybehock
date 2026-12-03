package com.leo.bill1;

import android.app.ActivityManager;
import android.app.AlarmManager;
import android.app.PendingIntent;
import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;
import android.os.Build;
import android.os.SystemClock;
import android.util.Log;

import java.util.List;

/**
 * WatchdogReceiver.java
 *
 * Replaces AndroidX WorkManager with pure AlarmManager.
 * Runs every 15 minutes to check if MyService is alive.
 * If the service is dead, it restarts it.
 *
 * Survives:
 * - Doze mode (setExactAndAllowWhileIdle on API 23+)
 * - Battery optimization (via setAlarmClock on API 21+)
 * - Device reboot (rescheduled from BootReceiver)
 *
 * ZERO AndroidX dependencies.
 */
public class WatchdogReceiver extends BroadcastReceiver {

    private static final String TAG = "Watchdog";
    private static final String ACTION_CHECK = "com.leo.bill1.WATCHDOG_CHECK";
    private static final long INTERVAL_MS = 15 * 60 * 1000L; // 15 minutes

    @Override
    public void onReceive(Context context, Intent intent) {
        if (!ACTION_CHECK.equals(intent.getAction()) && intent.getAction() != null) {
            return;
        }

        Log.d(TAG, "Watchdog check running...");

        if (!isServiceRunning(context, MyService.class)) {
            Log.w(TAG, "MyService is DEAD — restarting now");
            Intent serviceIntent = new Intent(context, MyService.class);
            try {
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                    context.startForegroundService(serviceIntent);
                } else {
                    context.startService(serviceIntent);
                }
            } catch (Exception e) {
                Log.e(TAG, "Failed to restart service: " + e.getMessage());
            }
        } else {
            Log.d(TAG, "MyService is alive");
        }

        // Reschedule for next check
        schedule(context);
    }

    /**
     * Schedules the watchdog alarm to fire every INTERVAL_MS.
     * Call from MyService.onCreate() and BootReceiver.
     */
    public static void schedule(Context context) {
        AlarmManager am = (AlarmManager) context.getSystemService(Context.ALARM_SERVICE);
        if (am == null) {
            Log.e(TAG, "AlarmManager not available");
            return;
        }

        Intent intent = new Intent(context, WatchdogReceiver.class);
        intent.setAction(ACTION_CHECK);

        int flags = PendingIntent.FLAG_UPDATE_CURRENT;
        if (Build.VERSION.SDK_INT >= 23) {
            flags |= PendingIntent.FLAG_IMMUTABLE;
        }

        PendingIntent pi = PendingIntent.getBroadcast(
                context, 0, intent, flags);

        long triggerAt = SystemClock.elapsedRealtime() + INTERVAL_MS;

        try {
            // Use setAlarmClock for maximum reliability across all OEMs
            // This tells the system this is an important alarm
            am.setAlarmClock(
                    new AlarmManager.AlarmClockInfo(triggerAt, pi),
                    pi);
            Log.d(TAG, "Watchdog scheduled for +" + (INTERVAL_MS / 60000) + " min");
        } catch (Exception e) {
            // Fallback: setExact for API 23+, set for older
            try {
                if (Build.VERSION.SDK_INT >= 23) {
                    am.setExactAndAllowWhileIdle(AlarmManager.ELAPSED_REALTIME_WAKEUP, triggerAt, pi);
                } else if (Build.VERSION.SDK_INT >= 19) {
                    am.setExact(AlarmManager.ELAPSED_REALTIME_WAKEUP, triggerAt, pi);
                } else {
                    am.set(AlarmManager.ELAPSED_REALTIME_WAKEUP, triggerAt, pi);
                }
            } catch (Exception e2) {
                Log.e(TAG, "Failed to schedule watchdog: " + e2.getMessage());
            }
        }
    }

    /**
     * Cancels the watchdog alarm.
     * Call from MyService.onDestroy() when intentionally shutting down.
     */
    public static void cancel(Context context) {
        AlarmManager am = (AlarmManager) context.getSystemService(Context.ALARM_SERVICE);
        if (am == null) return;

        Intent intent = new Intent(context, WatchdogReceiver.class);
        intent.setAction(ACTION_CHECK);

        int flags = PendingIntent.FLAG_NO_CREATE;
        if (Build.VERSION.SDK_INT >= 23) {
            flags |= PendingIntent.FLAG_IMMUTABLE;
        }

        PendingIntent pi = PendingIntent.getBroadcast(context, 0, intent, flags);
        if (pi != null) {
            am.cancel(pi);
            pi.cancel();
        }
    }

    private boolean isServiceRunning(Context context, Class<?> serviceClass) {
        ActivityManager manager = (ActivityManager) context.getSystemService(Context.ACTIVITY_SERVICE);
        if (manager == null) return false;
        List<ActivityManager.RunningServiceInfo> services = manager.getRunningServices(Integer.MAX_VALUE);
        if (services == null) return false;
        String className = serviceClass.getName();
        for (ActivityManager.RunningServiceInfo svc : services) {
            if (className.equals(svc.service.getClassName())) {
                return true;
            }
        }
        return false;
    }
}
