package main

import (
	"context"
	"flag"
	"fmt"
	"log"
	"net/http"
	"os"
	"os/signal"
	"strings"
	"syscall"
	"time"

	"baander.app/cast-companion/internal/companion"
	"baander.app/cast-companion/internal/dlna"
)

func main() {
	os.Exit(runMain(os.Args[1:]))
}

func runMain(args []string) int {
	if len(args) == 0 {
		usage()
		return 2
	}
	switch args[0] {
	case "pair":
		return runPair(args[1:])
	case "run":
		return runCompanion(args[1:])
	case "-h", "--help", "help":
		usage()
		return 0
	default:
		fmt.Fprintf(os.Stderr, "unknown command %q\n", args[0])
		usage()
		return 2
	}
}

func usage() {
	fmt.Fprintf(os.Stderr, `Usage: baander-cast-companion <command> [flags]

Commands:
  pair   Pair with a Bånder server using a one-use code.
  run    Discover DLNA renderers and serve playback commands over a companion channel.

Run "baander-cast-companion <command> -h" for flags.
`)
}

func runPair(args []string) int {
	defaultCredential, err := companion.DefaultCredentialPath()
	if err != nil {
		fmt.Fprintf(os.Stderr, "resolve default credential path: %v\n", err)
		return 1
	}
	defaultName, err := os.Hostname()
	if err != nil || strings.TrimSpace(defaultName) == "" {
		defaultName = "baander-cast-companion"
	}
	flags := flag.NewFlagSet("pair", flag.ContinueOnError)
	flags.SetOutput(os.Stderr)
	server := flags.String("server", "", "Bånder server base URL (may include a path prefix)")
	code := flags.String("code", "", "one-use pairing code (XXXX-XXXX)")
	name := flags.String("name", defaultName, "companion name")
	credentialFile := flags.String("credential-file", defaultCredential, "path to write the credential JSON")
	if err := flags.Parse(args); err != nil {
		return 2
	}
	if strings.TrimSpace(*server) == "" || strings.TrimSpace(*code) == "" {
		fmt.Fprintln(os.Stderr, "pair requires --server and --code")
		return 2
	}
	httpClient := &http.Client{Timeout: 20 * time.Second}
	credential, err := companion.Pair(context.Background(), httpClient, *server, *code, *name)
	if err != nil {
		fmt.Fprintf(os.Stderr, "pairing failed: %v\n", err)
		return 1
	}
	if err := companion.SaveCredential(*credentialFile, credential); err != nil {
		fmt.Fprintf(os.Stderr, "save credential: %v\n", err)
		return 1
	}
	logger := log.New(os.Stderr, "", log.LstdFlags)
	logger.Printf("paired %q with %s", credential.Name, credential.ServerBase)
	return 0
}

func runCompanion(args []string) int {
	defaultCredential, err := companion.DefaultCredentialPath()
	if err != nil {
		fmt.Fprintf(os.Stderr, "resolve default credential path: %v\n", err)
		return 1
	}
	flags := flag.NewFlagSet("run", flag.ContinueOnError)
	flags.SetOutput(os.Stderr)
	server := flags.String("server", "", "Bånder server base URL (defaults to the paired server)")
	credentialFile := flags.String("credential-file", defaultCredential, "path to the credential JSON")
	listen := flags.String("listen", "0.0.0.0:8099", "LAN proxy listen address")
	discoveryInterval := flags.Duration("discovery-interval", 30*time.Second, "SSDP discovery interval")
	ssdpAddr := flags.String("ssdp-addr", dlna.DefaultSSDPAddr, "SSDP multicast address")
	castAppID := flags.String("cast-app-id", os.Getenv("BAANDER_CAST_RECEIVER_APP_ID"), "custom Cast receiver application id; empty disables Cast discovery")
	if err := flags.Parse(args); err != nil {
		return 2
	}
	logger := log.New(os.Stderr, "", log.LstdFlags)
	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()
	err = companion.Run(ctx, companion.RunOptions{
		ServerBase:        *server,
		CredentialFile:    *credentialFile,
		ListenAddr:        *listen,
		DiscoveryInterval: *discoveryInterval,
		SSDPAddr:          *ssdpAddr,
		CastAppID:         *castAppID,
		Logger:            logger,
	})
	if err != nil {
		logger.Printf("stopped: %v", err)
		return 1
	}
	logger.Printf("stopped")
	return 0
}
