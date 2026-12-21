package ir.ellsms.smppbridge;

import org.junit.jupiter.api.Test;

import static org.junit.jupiter.api.Assertions.*;

/** TX + RX on separate ports (rx_port): receivers connect to rx_port, everything else to port. No database needed. */
class GatewayConfigTest {
    private static GatewayConfig cfg(String bindMode, int port, int rxPort) {
        return new GatewayConfig(9, "t", 1, true, "192.168.111.80", port, false, "ArmaghanCo", "pw", "", "3.4", bindMode,
            1, 50, 10, 30, 5, 5000, 5, 0, 1, 1, "auto", "udh", 1, 0, "international", true, null, 0, 0, 0, 0, rxPort);
    }

    @Test
    void receiversUseTheirOwnPortWhenSet() {
        GatewayConfig c = cfg("tx_rx", 6663, 15019);
        assertEquals(6663, c.portFor(false));
        assertEquals(15019, c.portFor(true));
    }

    @Test
    void zeroRxPortMeansTheSamePort() {
        GatewayConfig c = cfg("tx_rx", 5048, 0);
        assertEquals(5048, c.portFor(false));
        assertEquals(5048, c.portFor(true));
    }

    @Test
    void changingTheRxPortRebuildsTheSessions() {
        assertNotEquals(cfg("tx_rx", 6663, 15019).signature(), cfg("tx_rx", 6663, 15020).signature());
    }
}
