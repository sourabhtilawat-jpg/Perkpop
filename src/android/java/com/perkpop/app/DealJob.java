package com.perkpop.app;

import android.app.Notification;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.app.job.JobInfo;
import android.app.job.JobParameters;
import android.app.job.JobScheduler;
import android.app.job.JobService;
import android.content.ComponentName;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.os.Build;
import java.io.ByteArrayOutputStream;
import java.io.InputStream;
import java.lang.reflect.Constructor;
import java.net.HttpURLConnection;
import java.net.URL;
import org.json.JSONObject;

/** Every 15 minutes or so, asks Yatii whether a new deal was posted and shows a phone notification. */
public class DealJob extends JobService {
    static final int ID = 4107;
    static final String CHANNEL = "deals";

    static void schedule(Context c) {
        JobScheduler js = (JobScheduler) c.getSystemService(Context.JOB_SCHEDULER_SERVICE);
        JobInfo info = new JobInfo.Builder(ID, new ComponentName(c, DealJob.class))
            .setRequiredNetworkType(JobInfo.NETWORK_TYPE_ANY)
            .setPeriodic(15 * 60 * 1000L)
            .setPersisted(true)
            .build();
        js.schedule(info);
    }

    static void cancel(Context c) {
        ((JobScheduler) c.getSystemService(Context.JOB_SCHEDULER_SERVICE)).cancel(ID);
    }

    @Override
    public boolean onStartJob(final JobParameters p) {
        new Thread(new Runnable() {
            public void run() {
                try { check(DealJob.this); } catch (Exception e) { /* try again next time */ }
                jobFinished(p, false);
            }
        }).start();
        return true;
    }

    @Override
    public boolean onStopJob(JobParameters p) { return true; }

    static void check(Context c) throws Exception {
        SharedPreferences sp = c.getSharedPreferences("alerts", Context.MODE_PRIVATE);
        String url = sp.getString("url", "");
        if (!sp.getBoolean("on", false) || !url.startsWith("https://")) return;
        HttpURLConnection h = (HttpURLConnection) new URL(url).openConnection();
        h.setConnectTimeout(10000); h.setReadTimeout(10000); h.setInstanceFollowRedirects(false);
        if (h.getResponseCode() != 200) return;
        InputStream in = h.getInputStream();
        ByteArrayOutputStream o = new ByteArrayOutputStream();
        byte[] b = new byte[2048]; int n, tot = 0;
        while ((n = in.read(b)) > 0 && tot < 20000) { o.write(b, 0, n); tot += n; }
        JSONObject d = new JSONObject(o.toString("UTF-8"));
        int id = d.optInt("id", 0);
        if (id <= 0 || id <= sp.getInt("seen", 0)) return;
        sp.edit().putInt("seen", id).apply();
        notifyDeal(c, "New deal: " + d.optString("title"), d.optString("platform") + " \u00b7 \u20b9" + d.optString("price"));
    }

    static void notifyDeal(Context c, String title, String text) throws Exception {
        NotificationManager nm = (NotificationManager) c.getSystemService(Context.NOTIFICATION_SERVICE);
        if (Build.VERSION.SDK_INT >= 26) {
            // NotificationChannel is newer than the SDK jar this app is built with, so it is created by name.
            Class<?> ch = Class.forName("android.app.NotificationChannel");
            Constructor<?> k = ch.getConstructor(String.class, CharSequence.class, int.class);
            Object chan = k.newInstance(CHANNEL, "New deals", 4);
            NotificationManager.class.getMethod("createNotificationChannel", ch).invoke(nm, chan);
        }
        Intent open = new Intent(c, MainActivity.class);
        open.setFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TOP);
        int fl = Build.VERSION.SDK_INT >= 23 ? PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE : PendingIntent.FLAG_UPDATE_CURRENT;
        PendingIntent pi = PendingIntent.getActivity(c, 0, open, fl);
        Notification.Builder nb = new Notification.Builder(c);
        if (Build.VERSION.SDK_INT >= 26) nb.getClass().getMethod("setChannelId", String.class).invoke(nb, CHANNEL);
        nb.setSmallIcon(c.getApplicationInfo().icon).setContentTitle(title).setContentText(text).setContentIntent(pi).setAutoCancel(true);
        nm.notify((int) (System.currentTimeMillis() / 1000), nb.build());
    }
}
