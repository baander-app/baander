CC ?= cc
PKG_CONFIG ?= pkg-config
CFLAGS ?= -O2
CPPFLAGS += $(shell $(PKG_CONFIG) --cflags dvdread libbluray)
LDLIBS += $(shell $(PKG_CONFIG) --libs dvdread libbluray)

ifndef OUTPUT
$(error Set OUTPUT to a binary path in caller-owned scratch)
endif

.PHONY: all check
all: $(OUTPUT)

$(OUTPUT): src/probe.c src/confinement.h
	mkdir -p "$(dir $(OUTPUT))"
	$(CC) $(CPPFLAGS) $(CFLAGS) -std=c11 -Wall -Wextra -Werror $< -o "$@" $(LDFLAGS) $(LDLIBS)

check: $(OUTPUT)
	$(CC) $(CPPFLAGS) $(CFLAGS) -std=c11 -Wall -Wextra -Werror tests/probe_test.c -o "$(OUTPUT)-test" $(LDFLAGS) $(LDLIBS)
	"$(OUTPUT)-test"
	$(CC) $(CFLAGS) -std=c11 -Wall -Wextra -Werror tests/confinement_test.c -o "$(OUTPUT)-confinement-test" $(LDFLAGS)
	"$(OUTPUT)-confinement-test"
