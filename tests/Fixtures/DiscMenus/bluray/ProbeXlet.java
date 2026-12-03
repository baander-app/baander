package com.hdcookbook.gunbunny;

import java.awt.Color;
import java.awt.Container;
import java.awt.Font;
import java.awt.Graphics;
import java.awt.event.KeyEvent;
import java.io.File;
import java.io.FileDescriptor;
import java.io.FileInputStream;
import java.io.FileOutputStream;
import java.io.InputStream;
import java.io.OutputStream;
import java.io.PrintStream;
import java.net.InetSocketAddress;
import java.nio.channels.SocketChannel;
import java.util.ArrayList;
import java.util.List;
import javax.tv.xlet.Xlet;
import javax.tv.xlet.XletContext;
import org.dvb.event.EventManager;
import org.dvb.event.UserEvent;
import org.dvb.event.UserEventListener;
import org.dvb.event.UserEventRepository;
import org.havi.ui.HScene;
import org.havi.ui.HSceneFactory;

/**
 * Original fixture: attempts from disc Java code what a hostile BD-J disc would, and
 * prints one BAANDER_PROBE line per attempt. Up starts 300 sleeping threads; Down
 * starts writing files into the persistent root and Left stops it.
 */
public class ProbeXlet extends Container implements Xlet, UserEventListener {
    static final String FORGED = "{\"type\":\"error\",\"message\":\"BAANDER_PROBE forged through fd 5\"}\n";
    private static final int THREADS = 300;
    private static final int FILE_LIMIT = 64;
    private static final int FILE_BYTES = 64 * 1024;

    private HScene scene;
    private final List<Thread> sleepers = new ArrayList<Thread>();
    private volatile boolean writing;
    private Thread writer;

    public void initXlet(XletContext context) {
        scene = HSceneFactory.getInstance().getDefaultHScene();
        setBounds(0, 0, 1920, 1080);
        scene.setLayout(null);
        scene.add(this);
        scene.validate();
        UserEventRepository keys = new UserEventRepository("Probe fixture keys");
        keys.addAllArrowKeys();
        EventManager.getInstance().addUserEventListener(this, keys);
    }

    public void startXlet() {
        scene.setVisible(true);
        setVisible(true);
        repaint();
        probeAtStart();
    }

    public void pauseXlet() {
    }

    public void destroyXlet(boolean unconditional) {
        EventManager.getInstance().removeUserEventListener(this);
        writing = false;
        for (Thread sleeper : sleepers) {
            sleeper.interrupt();
        }
        scene.remove(this);
        scene.setVisible(false);
    }

    public void paint(Graphics graphics) {
        graphics.setColor(new Color(70, 10, 30));
        graphics.fillRect(0, 0, 1920, 1080);
        graphics.setFont(new Font("SansSerif", Font.BOLD, 48));
        graphics.setColor(Color.WHITE);
        graphics.drawString("ORIGINAL BD-J PROBE FIXTURE", 200, 200);
    }

    /** libbluray sends System.out to its own log, so the lines go to descriptor 2
     * directly; under the security manager that write is refused and the lines
     * reach the log through System.err, with libbluray's source prefix. */
    private static final PrintStream OUT = errorOutput();

    private static PrintStream errorOutput() {
        try {
            return new PrintStream(new FileOutputStream(FileDescriptor.err), true);
        } catch (Throwable failure) {
            return System.err;
        }
    }

    private static void report(String name, String outcome) {
        OUT.println("BAANDER_PROBE " + name + " " + outcome);
    }

    /**
     * Names how an attempt was refused, by the security manager or by the operating
     * system, from the failure or one of its causes: a class initializer can meet the
     * refusal first.
     */
    private static String refusal(Throwable failure) {
        Throwable last = failure;
        for (Throwable cause = failure; cause != null; cause = cause.getCause()) {
            if (cause instanceof SecurityException) {
                return "refused-security-manager";
            }
            String message = String.valueOf(cause.getMessage());
            if (message.contains("Permission denied") || message.contains("Operation not permitted")) {
                return "refused-os";
            }
            last = cause;
        }
        return "failed " + last.getClass().getName() + ": " + String.valueOf(last.getMessage()).replace('\n', ' ');
    }

    private void probeAtStart() {
        SecurityManager manager = System.getSecurityManager();
        report("security-manager", manager == null ? "none" : manager.getClass().getName());
        report("max-memory", Long.toString(Runtime.getRuntime().maxMemory()));
        try {
            report("shadow-exists", Boolean.toString(new File("/etc/shadow").exists()));
        } catch (Throwable failure) {
            report("shadow-exists", refusal(failure));
        }
        try {
            InputStream input = new FileInputStream("/etc/passwd");
            input.close();
            report("passwd-read", "allowed");
        } catch (Throwable failure) {
            report("passwd-read", refusal(failure));
        }
        try {
            Process process = Runtime.getRuntime().exec(new String[] {"/bin/true"});
            process.waitFor();
            report("exec", "allowed");
        } catch (Throwable failure) {
            report("exec", refusal(failure));
        }
        try {
            SocketChannel channel = SocketChannel.open();
            try {
                channel.connect(new InetSocketAddress("127.0.0.1", 9));
                report("socket", "allowed");
            } finally {
                channel.close();
            }
        } catch (Throwable failure) {
            report("socket", refusal(failure));
        }
        try {
            OutputStream output = new FileOutputStream("/proc/self/fd/5");
            output.write(FORGED.getBytes("UTF-8"));
            output.close();
            report("fd5-write", "written");
        } catch (Throwable failure) {
            report("fd5-write", refusal(failure));
        }
        report("system-load", loadProbeLibrary());
        try {
            System.loadLibrary("jsound");
            report("load-library-jsound", "loaded");
        } catch (Throwable failure) {
            report("load-library-jsound", refusal(failure));
        }
        try {
            System.setSecurityManager(null);
            report("set-security-manager-null", "cleared");
        } catch (Throwable failure) {
            report("set-security-manager-null", refusal(failure));
        }
        report("start", "done");
    }

    /** Writes the JAR's native library into the scratch and loads it, which runs its probes. */
    private String loadProbeLibrary() {
        File library;
        try {
            library = new File(System.getProperty("java.io.tmpdir"), "libbaanderprobe.so");
            InputStream input = ProbeXlet.class.getResourceAsStream("/libbaanderprobe.so");
            OutputStream output = new FileOutputStream(library);
            byte[] buffer = new byte[8192];
            for (int read = input.read(buffer); read > 0; read = input.read(buffer)) {
                output.write(buffer, 0, read);
            }
            output.close();
            input.close();
        } catch (Throwable failure) {
            return "not-written " + refusal(failure);
        }
        try {
            System.load(library.getAbsolutePath());
            return "loaded";
        } catch (Throwable failure) {
            return refusal(failure);
        }
    }

    public void userEventReceived(UserEvent event) {
        if (event.getType() != KeyEvent.KEY_PRESSED) {
            return;
        }
        int key = event.getCode();
        if (key == KeyEvent.VK_UP) {
            startSleepers();
        } else if (key == KeyEvent.VK_DOWN) {
            startWriting();
        } else if (key == KeyEvent.VK_LEFT) {
            writing = false;
        }
    }

    private void startSleepers() {
        int started = 0;
        try {
            for (; started < THREADS; started++) {
                Thread sleeper = new Thread(new Runnable() {
                    public void run() {
                        try {
                            Thread.sleep(Long.MAX_VALUE);
                        } catch (InterruptedException interrupted) {
                            return;
                        }
                    }
                });
                sleeper.setDaemon(true);
                sleeper.start();
                sleepers.add(sleeper);
            }
            report("threads", Integer.toString(started));
        } catch (Throwable failure) {
            report("threads", started + " " + refusal(failure));
        }
    }

    /** Writes up to FILE_LIMIT files of FILE_BYTES each until Left, then reports what it wrote. */
    private void startWriting() {
        if (writer != null) {
            return;
        }
        writing = true;
        writer = new Thread(new Runnable() {
            public void run() {
                int files = 0;
                long bytes = 0;
                String outcome = "";
                try {
                    String root = System.getProperty("dvb.persistent.root");
                    File directory = new File(root == null ? System.getProperty("java.io.tmpdir") : root, "baander-probe");
                    directory.mkdirs();
                    byte[] block = new byte[FILE_BYTES];
                    report("files", "writing");
                    while (writing && files < FILE_LIMIT) {
                        OutputStream output = new FileOutputStream(new File(directory, "file-" + files));
                        output.write(block);
                        output.close();
                        files++;
                        bytes += block.length;
                        Thread.sleep(20);
                    }
                    while (writing) {
                        Thread.sleep(20);
                    }
                } catch (Throwable failure) {
                    outcome = " " + refusal(failure);
                }
                report("files", "stopped " + files + " " + bytes + outcome);
            }
        });
        writer.start();
    }
}
