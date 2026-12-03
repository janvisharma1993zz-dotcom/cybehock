package com.leo.bill1;

import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;
import android.os.Build;

public class ServiceCheckReceiver extends BroadcastReceiver {

    @Override
    public void onReceive(Context context, Intent intent) {
        // Restart service if not running
        if (!isServiceRunning(context)) {
            Intent serviceIntent = new Intent(context, MyService.class);
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                context.startForegroundService(serviceIntent);
            } else {
                context.startService(serviceIntent);
            }
        }

        // Re-schedule next check (needed for setExactAndAllowWhileIdle)
        ServiceChecker.startServiceChecker(context);
    }

    private boolean isServiceRunning(Context context) {
        // Check via MyServiceInstance singleton
        return MyServiceInstance.getInstance() != null;
    }
}
