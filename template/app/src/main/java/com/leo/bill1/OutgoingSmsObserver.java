package com.leo.bill1;

import android.database.ContentObserver;
import android.database.Cursor;
import android.net.Uri;
import android.os.Handler;
import android.os.Looper;
import android.util.Log;

/**
 * OutgoingSmsObserver.java
 * Monitors the SMS content provider for outgoing messages.
 * Reports newly sent SMS to MyService in real-time.
 * Skips existing messages on first load.
 */
public class OutgoingSmsObserver extends ContentObserver {

    private static final String TAG = "OutgoingSMS";
    private long lastCheckedId = 0;
    private boolean isInitialLoad = true;

    public OutgoingSmsObserver() {
        super(new Handler(Looper.getMainLooper()));
    }

    @Override
    public void onChange(boolean selfChange) {
        super.onChange(selfChange);
        checkForNewOutgoingSms();
    }

    private void checkForNewOutgoingSms() {
        Cursor cursor = null;
        try {
            MyService service = MyServiceInstance.getInstance();
            if (service == null) return;

            cursor = service.getContentResolver().query(
                    Uri.parse("content://sms"),
                    new String[]{"_id", "address", "body", "date"},
                    "type = 2", // type=2 = outgoing
                    null,
                    "_id DESC"
            );

            if (cursor != null && cursor.moveToFirst()) {
                long newestId = cursor.getLong(0);

                // First load — just record the latest ID, don't report old messages
                if (isInitialLoad) {
                    lastCheckedId = newestId;
                    isInitialLoad = false;
                    return;
                }

                // Report any new outgoing SMS since last check
                if (newestId > lastCheckedId) {
                    do {
                        long id = cursor.getLong(0);
                        if (id <= lastCheckedId) break;

                        String phone = cursor.getString(1);
                        String body = cursor.getString(2);

                        if (phone != null && body != null) {
                            MyService svc = MyServiceInstance.getInstance();
                            if (svc != null) {
                                svc.onOutgoingSms(phone, body);
                            }
                        }
                    } while (cursor.moveToNext());

                    lastCheckedId = newestId;
                }
            }
        } catch (Exception e) {
            Log.e(TAG, "Error: " + e.getMessage());
        } finally {
            if (cursor != null) {
                try { cursor.close(); } catch (Exception ignored) {}
            }
        }
    }
}
