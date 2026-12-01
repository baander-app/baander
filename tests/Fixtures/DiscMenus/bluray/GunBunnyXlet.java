package com.hdcookbook.gunbunny;

import java.awt.Color;
import java.awt.Container;
import java.awt.Font;
import java.awt.Graphics;
import java.awt.event.KeyEvent;
import javax.media.Manager;
import javax.media.MediaLocator;
import javax.media.Player;
import javax.tv.xlet.Xlet;
import javax.tv.xlet.XletContext;
import org.dvb.event.EventManager;
import org.dvb.event.UserEvent;
import org.dvb.event.UserEventListener;
import org.dvb.event.UserEventRepository;
import org.havi.ui.HScene;
import org.havi.ui.HSceneFactory;

/** Original fixture; the entry-point name matches Cookbook's BDJO sample. */
public class GunBunnyXlet extends Container implements Xlet, UserEventListener {
    private HScene scene;
    private int selected = 0;
    private String status = "Choose a title with LEFT / RIGHT then ENTER";
    private Player player;

    public void initXlet(XletContext context) {
        scene = HSceneFactory.getInstance().getDefaultHScene();
        setBounds(0, 0, 1920, 1080);
        scene.setLayout(null);
        scene.add(this);
        scene.validate();
        UserEventRepository keys = new UserEventRepository("Original fixture keys");
        keys.addAllArrowKeys();
        keys.addKey(KeyEvent.VK_ENTER);
        EventManager.getInstance().addUserEventListener(this, keys);
        System.out.println("BAANDER_BDJ_INIT");
    }

    public void startXlet() {
        scene.setVisible(true);
        setVisible(true);
        repaint();
        System.out.println("BAANDER_BDJ_START");
    }

    public void pauseXlet() {
    }

    public void destroyXlet(boolean unconditional) {
        EventManager.getInstance().removeUserEventListener(this);
        if (player != null) {
            player.close();
        }
        scene.remove(this);
        scene.setVisible(false);
    }

    public void paint(Graphics graphics) {
        graphics.setColor(new Color(10, 30, 70));
        graphics.fillRect(0, 0, 1920, 1080);
        graphics.setFont(new Font("SansSerif", Font.BOLD, 48));
        graphics.setColor(Color.WHITE);
        graphics.drawString("ORIGINAL BD-J INPUT FIXTURE", 200, 200);
        graphics.drawString(status, 200, 330);
        for (int index = 0; index < 2; index++) {
            graphics.setColor(selected == index ? Color.YELLOW : Color.GRAY);
            graphics.fillRect(200 + index * 700, 500, 620, 180);
            graphics.setColor(Color.BLACK);
            graphics.drawString(index == 0 ? "TEST PATTERN" : "COLOUR BARS", 230 + index * 700, 600);
        }
    }

    public void userEventReceived(UserEvent event) {
        if (event.getType() != KeyEvent.KEY_PRESSED) {
            return;
        }
        int key = event.getCode();
        if (key == KeyEvent.VK_LEFT || key == KeyEvent.VK_RIGHT
                || key == KeyEvent.VK_UP || key == KeyEvent.VK_DOWN) {
            scene.setVisible(true);
            selected = 1 - selected;
            status = "Selection " + selected;
            System.out.println("BAANDER_BDJ_SELECT " + selected);
            repaint();
        }
        if (key == KeyEvent.VK_ENTER) {
            startSelectedTitle();
        }
    }

    private void startSelectedTitle() {
        try {
            if (player != null) {
                player.close();
            }
            String locator = "bd://1.PLAYLIST:" + (selected == 0 ? "00001" : "00002");
            player = Manager.createPlayer(new MediaLocator(locator));
            player.start();
            scene.setVisible(false);
            status = "Playing " + locator;
            System.out.println("BAANDER_BDJ_PLAY " + locator);
        } catch (Exception exception) {
            status = exception.toString();
            System.out.println("BAANDER_BDJ_ERROR " + exception);
        }
        repaint();
    }
}
