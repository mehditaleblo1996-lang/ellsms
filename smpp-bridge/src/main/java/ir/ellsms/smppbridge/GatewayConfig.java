package ir.ellsms.smppbridge;

/**
 * One SMPP gateway as configured on the ELLSMS panel (ellsms_sms_gateways + ellsms_sms_gateway_smpp_connectors).
 * {@link #signature()} changes whenever anything that affects the sessions changes, so the manager can
 * rebuild exactly the gateways whose configuration moved.
 */
public record GatewayConfig(
    int gatewayId, String code, int configVersion, boolean sendEnabled,
    String host, int port, boolean useTls, String systemId, String password, String systemType,
    String interfaceVersion, String bindMode, int sessionCount, int tps, int windowSize,
    int enquireLinkS, int reconnectDelayS, int submitTimeoutMs,
    int sourceTon, int sourceNpi, int destTon, int destNpi,
    String dataCoding, String longMessage, int registeredDelivery, int validityMinutes,
    String destinationFormat, boolean receiveEnabled, String passwordError,
    // Part sizes in characters set on the panel (ellsms_sms_gateways.part_*); 0 = the protocol size.
    int partFaSingle, int partFaMulti, int partEnSingle, int partEnMulti,
    // Port of the receiver (RX) sessions in TX + RX mode when the SMSC takes them on a port of their own
    // (ellsms_sms_gateway_smpp_connectors.rx_port); 0 = the same port as the transmitters.
    int rxPort
) {
    /** The port a session of {@code rx} (receiver) kind connects to. */
    public int portFor(boolean rx) {
        return rx && rxPort > 0 ? rxPort : port;
    }

    /** The gateway's single-part and per-part sizes (characters) for a message of data_coding {@code dc}. */
    public int[] partChars(byte dc) {
        return dc == Codec.DC_UCS2 ? new int[]{partFaSingle, partFaMulti} : new int[]{partEnSingle, partEnMulti};
    }

    public String signature() {
        return String.join("|", String.valueOf(configVersion), host, String.valueOf(port), String.valueOf(useTls),
            systemId, String.valueOf(password == null ? 0 : password.hashCode()), systemType, interfaceVersion, bindMode,
            String.valueOf(sessionCount), String.valueOf(windowSize), String.valueOf(enquireLinkS),
            String.valueOf(reconnectDelayS), String.valueOf(submitTimeoutMs), String.valueOf(receiveEnabled),
            String.valueOf(rxPort));
    }
}
