package cast

import (
	"context"
	"crypto/rand"
	"crypto/rsa"
	"crypto/tls"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/binary"
	"encoding/json"
	"io"
	"math/big"
	"net"
	"sync"
	"testing"
	"time"

	proto "github.com/gogo/protobuf/proto"
	pb "github.com/vishen/go-chromecast/cast/proto"
)

func testTLSCertificate(t *testing.T) tls.Certificate {
	t.Helper()
	key, err := rsa.GenerateKey(rand.Reader, 2048)
	if err != nil {
		t.Fatal(err)
	}
	template := &x509.Certificate{
		SerialNumber: big.NewInt(1),
		Subject:      pkix.Name{CommonName: "cast-test"},
		NotBefore:    time.Now().Add(-time.Hour),
		NotAfter:     time.Now().Add(time.Hour),
		KeyUsage:     x509.KeyUsageKeyEncipherment | x509.KeyUsageDigitalSignature,
		ExtKeyUsage:  []x509.ExtKeyUsage{x509.ExtKeyUsageServerAuth},
		IPAddresses:  []net.IP{net.ParseIP("127.0.0.1")},
	}
	der, err := x509.CreateCertificate(rand.Reader, template, template, &key.PublicKey, key)
	if err != nil {
		t.Fatal(err)
	}
	return tls.Certificate{Certificate: [][]byte{der}, PrivateKey: key}
}

func startCastFixture(t *testing.T, handle func(net.Conn)) (host string, port int) {
	t.Helper()
	listener, err := tls.Listen("tcp", "127.0.0.1:0", &tls.Config{Certificates: []tls.Certificate{testTLSCertificate(t)}})
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = listener.Close() })
	go func() {
		conn, err := listener.Accept()
		if err != nil {
			return
		}
		defer conn.Close()
		handle(conn)
	}()
	addr := listener.Addr().(*net.TCPAddr)
	return "127.0.0.1", addr.Port
}

func readCastFrame(conn net.Conn) (*pb.CastMessage, []byte, error) {
	var length uint32
	if err := binary.Read(conn, binary.BigEndian, &length); err != nil {
		return nil, nil, err
	}
	if length == 0 || length > maxCastFrameBytes {
		return nil, nil, io.ErrUnexpectedEOF
	}
	frame := make([]byte, length)
	if _, err := io.ReadFull(conn, frame); err != nil {
		return nil, nil, err
	}
	message := &pb.CastMessage{}
	if err := proto.Unmarshal(frame, message); err != nil {
		return nil, nil, err
	}
	return message, []byte(message.GetPayloadUtf8()), nil
}

func writeCastFrame(conn net.Conn, namespace, source, destination string, payload any) error {
	encoded, err := json.Marshal(payload)
	if err != nil {
		return err
	}
	text := string(encoded)
	version := pb.CastMessage_CASTV2_1_0
	payloadType := pb.CastMessage_STRING
	data, err := proto.Marshal(&pb.CastMessage{
		ProtocolVersion: &version, SourceId: &source, DestinationId: &destination,
		Namespace: &namespace, PayloadType: &payloadType, PayloadUtf8: &text,
	})
	if err != nil {
		return err
	}
	var length [4]byte
	binary.BigEndian.PutUint32(length[:], uint32(len(data)))
	if _, err := conn.Write(length[:]); err != nil {
		return err
	}
	_, err = conn.Write(data)
	return err
}

func TestTransportConcurrentWritesRequestsAndPing(t *testing.T) {
	const sends = 16
	received := make(chan map[string]any, sends+2)
	host, port := startCastFixture(t, func(conn net.Conn) {
		for i := 0; i < sends+1; i++ {
			_, payload, err := readCastFrame(conn)
			if err != nil {
				return
			}
			var fields map[string]any
			_ = json.Unmarshal(payload, &fields)
			if fields["type"] == "PING" {
				continue
			}
			if _, ok := fields["index"]; !ok {
				_ = writeCastFrame(conn, "urn:test", "receiver-0", "sender-0", map[string]any{
					"type": "RECEIVER_STATUS", "requestId": fields["requestId"],
				})
				continue
			}
			received <- fields
		}
		// Send a PING then an oversized frame; the client must answer PING and reject the frame.
		_ = writeCastFrame(conn, "urn:test", "receiver-0", "sender-0", map[string]any{"type": "PING", "requestId": -1})
		_, _ = conn.Write([]byte{0x7f, 0xff, 0xff, 0xff})
		<-time.After(5 * time.Second)
	})
	transport, err := DialTransport(context.Background(), host, port)
	if err != nil {
		t.Fatal(err)
	}
	defer transport.Close()
	response, err := transport.Request(context.Background(), "urn:test", "receiver-0", map[string]any{"probe": true})
	if err != nil || response["type"] != "RECEIVER_STATUS" {
		t.Fatalf("request response=%v err=%v", response, err)
	}
	var wg sync.WaitGroup
	for i := 0; i < sends; i++ {
		wg.Add(1)
		go func(index int) {
			defer wg.Done()
			if err := transport.Send(context.Background(), "urn:test", "receiver-0", map[string]any{"probe": true, "index": index}); err != nil {
				t.Errorf("send %d: %v", index, err)
			}
		}(i)
	}
	wg.Wait()
	for i := 0; i < sends; i++ {
		select {
		case <-received:
		case <-time.After(3 * time.Second):
			t.Fatal("concurrent sends did not arrive as valid frames")
		}
	}
	select {
	case <-transport.Done():
	case <-time.After(3 * time.Second):
		t.Fatal("transport did not close on oversized frame")
	}
	if transport.Err() == nil {
		t.Fatal("oversized frame should record a transport error")
	}
}

func TestTransportDeliversCustomMessages(t *testing.T) {
	host, port := startCastFixture(t, func(conn net.Conn) {
		_, _, _ = readCastFrame(conn) // CONNECT
		_ = writeCastFrame(conn, DefaultNamespace, "transport-1", "sender-0", map[string]any{"type": "state", "state": "playing", "position": 4})
		<-time.After(2 * time.Second)
	})
	transport, err := DialTransport(context.Background(), host, port)
	if err != nil {
		t.Fatal(err)
	}
	defer transport.Close()
	got := make(chan map[string]any, 1)
	transport.SetCustomMessageHandler(func(namespace string, payload []byte) {
		var fields map[string]any
		_ = json.Unmarshal(payload, &fields)
		got <- fields
	})
	_ = transport.Send(context.Background(), "urn:x-cast:com.google.cast.tp.connection", "receiver-0", map[string]any{"type": "CONNECT"})
	select {
	case fields := <-got:
		if fields["type"] != "state" || fields["state"] != "playing" {
			t.Fatalf("unexpected custom payload %#v", fields)
		}
	case <-time.After(3 * time.Second):
		t.Fatal("custom message not delivered")
	}
}
