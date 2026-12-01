CC ?= cc
CXX ?= c++
PKG_CONFIG ?= pkg-config
CFLAGS ?= -O2
CXXFLAGS ?= -O2
CPPFLAGS += $(shell $(PKG_CONFIG) --cflags dvdread libbluray)
LDLIBS += $(shell $(PKG_CONFIG) --libs dvdread libbluray)
MENU_CPPFLAGS = $(shell $(PKG_CONFIG) --cflags dvdnav zlib)
MENU_LDLIBS = $(shell $(PKG_CONFIG) --libs dvdnav zlib)

ifndef OUTPUT
$(error Set OUTPUT to a binary path in caller-owned scratch)
endif
MENU_OUTPUT ?= $(dir $(OUTPUT))baander-disc-menu

.PHONY: all check
all: $(OUTPUT) $(MENU_OUTPUT)

$(OUTPUT): src/probe.c src/confinement.h
	mkdir -p "$(dir $(OUTPUT))"
	$(CC) $(CPPFLAGS) $(CFLAGS) -std=c11 -Wall -Wextra -Werror $< -o "$@" $(LDFLAGS) $(LDLIBS)

$(MENU_OUTPUT): src/menu.cpp src/confinement.h src/overlay.h src/spu.h
	mkdir -p "$(dir $(MENU_OUTPUT))"
	$(CXX) $(MENU_CPPFLAGS) $(CXXFLAGS) -std=c++20 -Wall -Wextra -Werror $< -o "$@" $(LDFLAGS) $(MENU_LDLIBS)

check: all
	$(CC) $(CPPFLAGS) $(CFLAGS) -std=c11 -Wall -Wextra -Werror tests/probe_test.c -o "$(OUTPUT)-test" $(LDFLAGS) $(LDLIBS)
	"$(OUTPUT)-test"
	$(CC) $(CFLAGS) -std=c11 -Wall -Wextra -Werror tests/confinement_test.c -o "$(OUTPUT)-confinement-test" $(LDFLAGS)
	"$(OUTPUT)-confinement-test"
	$(CXX) $(MENU_CPPFLAGS) $(CXXFLAGS) -std=c++20 -Wall -Wextra -Werror tests/menu_test.cpp -o "$(MENU_OUTPUT)-test" $(LDFLAGS) $(MENU_LDLIBS)
	"$(MENU_OUTPUT)-test"
