package companion

import (
	"context"
	"errors"
	"log"
	"net/http"
	"strings"
	"sync"
	"time"

	"baander.app/cast-companion/internal/api"
	"baander.app/cast-companion/internal/channel"
	"baander.app/cast-companion/internal/dlna"
	"baander.app/cast-companion/internal/media"
)

const (
	defaultListenAddr        = "0.0.0.0:8099"
	defaultDiscoveryInterval = 30 * time.Second
	defaultHTTPTimeout       = 20 * time.Second
)

// RunOptions configures the runtime companion process.
type RunOptions struct {
	ServerBase        string
	CredentialFile    string
	ListenAddr        string
	DiscoveryInterval time.Duration
	SSDPAddr          string
	HTTPClient        *http.Client
	Logger            *log.Logger

	// Optional injectable pieces for tests.
	Discovery       dlna.Discovery
	NewController   func(ctx context.Context, device dlna.Device) (channel.Controller, error)
	ObserveInterval time.Duration
	RenewInterval   time.Duration
	ReconnectMin    time.Duration
	ReconnectMax    time.Duration
}

type channelMediaAdapter struct {
	session *media.GrantSession
}

func (a *channelMediaAdapter) Arm(ctx context.Context, destinationID string, item channel.Media) (string, error) {
	return a.session.Arm(ctx, destinationID, item.Kind, item.PublicID)
}

func (a *channelMediaAdapter) Renew(ctx context.Context) error {
	return a.session.Renew(ctx)
}

func (a *channelMediaAdapter) Release(ctx context.Context) error {
	return a.session.Release(ctx)
}

type activeReceiver struct {
	device     dlna.Device
	controller channel.Controller
	cancel     context.CancelFunc
}

// Run starts the LAN proxy, discovers renderers and keeps one authenticated
// channel per renderer until ctx is canceled or the credential is refused.
func Run(ctx context.Context, opts RunOptions) error {
	logger := opts.Logger
	if logger == nil {
		logger = log.Default()
	}
	credentialFile := strings.TrimSpace(opts.CredentialFile)
	if credentialFile == "" {
		defaultPath, err := DefaultCredentialPath()
		if err != nil {
			return err
		}
		credentialFile = defaultPath
	}
	credential, err := LoadCredential(credentialFile)
	if err != nil {
		return err
	}
	serverBase := strings.TrimSpace(opts.ServerBase)
	if serverBase == "" {
		serverBase = credential.ServerBase
	}
	base, err := api.ParseBase(serverBase)
	if err != nil {
		return err
	}
	listenAddr := strings.TrimSpace(opts.ListenAddr)
	if listenAddr == "" {
		listenAddr = defaultListenAddr
	}
	discoveryInterval := opts.DiscoveryInterval
	if discoveryInterval <= 0 {
		discoveryInterval = defaultDiscoveryInterval
	}
	httpClient := opts.HTTPClient
	if httpClient == nil {
		httpClient = &http.Client{Timeout: defaultHTTPTimeout}
	}

	registry := media.NewGrantRegistry()
	proxy, err := media.NewProxy(media.ProxyConfig{
		Upstream:   base,
		Registry:   registry,
		ListenAddr: listenAddr,
	})
	if err != nil {
		return err
	}
	if err := proxy.Start(); err != nil {
		return err
	}
	defer func() {
		closeCtx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
		defer cancel()
		if err := proxy.Close(closeCtx); err != nil {
			logger.Printf("close proxy: %v", err)
		}
	}()

	discovery := opts.Discovery
	if discovery == nil {
		discovery = &dlna.SSDPDiscoverer{SSDPAddr: opts.SSDPAddr}
	}
	newController := opts.NewController
	if newController == nil {
		newController = func(ctx context.Context, device dlna.Device) (channel.Controller, error) {
			return dlna.NewRenderer(ctx, device, dlna.RendererOptions{})
		}
	}
	grantClient := media.NewGrantClient(base, credential.CompanionID, credential.Credential, httpClient)

	runCtx, cancelRun := context.WithCancel(ctx)
	defer cancelRun()

	var (
		mu     sync.Mutex
		active = make(map[string]*activeReceiver)
		wait   sync.WaitGroup
	)
	fatalCh := make(chan error, 1)
	reportFatal := func(err error) {
		if err == nil {
			return
		}
		select {
		case fatalCh <- err:
		default:
		}
	}

	startReceiver := func(device dlna.Device) {
		endpointID := strings.TrimSpace(device.EndpointID)
		if endpointID == "" {
			if strings.TrimSpace(device.UDN) == "" {
				logger.Printf("discovery: receiver without UDN skipped")
				return
			}
			device.EndpointID = dlna.EndpointIDForUDN(device.UDN)
			endpointID = device.EndpointID
		}
		name := strings.TrimSpace(device.FriendlyName)
		if name == "" {
			name = strings.TrimSpace(device.UDN)
		}
		mu.Lock()
		_, exists := active[endpointID]
		mu.Unlock()
		if exists {
			return
		}
		controllerCtx, cancelController := context.WithTimeout(runCtx, 10*time.Second)
		controller, err := newController(controllerCtx, device)
		cancelController()
		if err != nil {
			logger.Printf("discovery: receiver %s unavailable: %v", endpointID, err)
			return
		}
		session := media.NewGrantSession(grantClient, registry, endpointID, proxy.BaseFor(device.Host))
		receiverCtx, cancelReceiver := context.WithCancel(runCtx)
		runnerConfig := channel.Config{
			Base:            base,
			HTTPClient:      httpClient,
			CompanionID:     credential.CompanionID,
			Credential:      credential.Credential,
			DeviceID:        credential.DeviceID,
			EndpointID:      endpointID,
			Name:            name,
			Controller:      controller,
			Media:           &channelMediaAdapter{session: session},
			ObserveInterval: opts.ObserveInterval,
			RenewInterval:   opts.RenewInterval,
			ReconnectMin:    opts.ReconnectMin,
			ReconnectMax:    opts.ReconnectMax,
			Logger:          logger,
		}
		runner, err := channel.NewRunner(runnerConfig)
		if err != nil {
			_ = controller.Close()
			cancelReceiver()
			logger.Printf("discovery: receiver %s skipped: %v", endpointID, err)
			return
		}
		record := &activeReceiver{device: device, controller: controller, cancel: cancelReceiver}
		mu.Lock()
		if _, exists := active[endpointID]; exists {
			mu.Unlock()
			cancelReceiver()
			_ = controller.Close()
			return
		}
		active[endpointID] = record
		mu.Unlock()
		wait.Add(1)
		go func() {
			defer wait.Done()
			err := runner.Run(receiverCtx)
			if err != nil {
				cancelRun()
				reportFatal(err)
			}
		}()
		logger.Printf("discovered receiver %s (%s)", name, endpointID)
	}

	discover := func() {
		discoverCtx, cancel := context.WithTimeout(runCtx, 15*time.Second)
		devices, err := discovery.Discover(discoverCtx)
		cancel()
		if err != nil {
			if runCtx.Err() == nil {
				logger.Printf("discovery: %v", err)
			}
			return
		}
		for _, device := range devices {
			if runCtx.Err() != nil {
				return
			}
			startReceiver(device)
		}
	}

	discover()
	ticker := time.NewTicker(discoveryInterval)
	defer ticker.Stop()

	var runErr error
loop:
	for {
		select {
		case <-ctx.Done():
			break loop
		case err := <-fatalCh:
			runErr = err
			if errors.Is(err, api.ErrCredentialRejected) {
				logger.Printf("companion credential rejected; stopping")
			} else {
				logger.Printf("receiver channel stopped: %v", err)
			}
			break loop
		case <-ticker.C:
			discover()
		}
	}
	cancelRun()
	mu.Lock()
	receivers := make([]*activeReceiver, 0, len(active))
	for _, receiver := range active {
		receivers = append(receivers, receiver)
	}
	mu.Unlock()
	for _, receiver := range receivers {
		receiver.cancel()
	}
	wait.Wait()
	return runErr
}
