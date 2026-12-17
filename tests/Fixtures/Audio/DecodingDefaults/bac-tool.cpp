// Test tooling for the audio decoding defaults, linked against libbac.a.
//
//   bac-tool encode IN.f32 OUT.aac CHANNELS MODE
//       Encodes interleaved float32 48 kHz PCM, in the codec's canonical channel
//       order, to AAC-LC ADTS at 64 kbit/s per channel in the AacChannelMode MODE
//       (0 for the default layout of the channel count, or 7, 12, 14, 33).
//   bac-tool loas-to-adts IN.loas OUT.aac
//       Rewraps the access units of a single-layer AAC-LC LOAS stream in ADTS, so
//       that FFmpeg demuxes it as codec "aac" rather than "aac_latm". MPEG Surround
//       data in the fill elements travels unchanged.
//   bac-tool decode IN.aac OUT.f32 TRIM DRAIN
//       Decodes an ADTS stream one frame at a time, as the FFmpeg wrapper does. TRIM 1
//       drops the first aac_decoder_delay samples; DRAIN 1 appends aac_decoder_flush.
#include <algorithm>
#include <cstdio>
#include <cstdlib>
#include <cstring>
#include <string>
#include <vector>

#include "aac.h"
#include "latm.h"

namespace {

std::vector<uint8_t> read_all(const char* path) {
  std::vector<uint8_t> s;
  FILE* in = std::fopen(path, "rb");
  if (!in) {
    std::perror(path);
    std::exit(1);
  }
  for (int c; (c = std::fgetc(in)) != EOF;) {
    s.push_back((uint8_t)c);
  }
  std::fclose(in);
  return s;
}

FILE* open_out(const char* path) {
  FILE* out = std::fopen(path, "wb");
  if (!out) {
    std::perror(path);
    std::exit(1);
  }
  return out;
}

int encode(const char* in_path, const char* out_path, int channels, int mode) {
  FILE* in = std::fopen(in_path, "rb");
  if (!in) {
    std::perror(in_path);
    return 1;
  }
  FILE* out = open_out(out_path);
  AacEncoderHandle enc = aac_encoder_create(48000, channels, 64000 * channels, AAC_AOT_LC, AAC_RC_CBR);
  if (!enc) {
    std::fprintf(stderr, "encoder creation failed\n");
    return 1;
  }
  if (mode != 0 && aac_encoder_set_channel_mode(enc, (AacChannelMode)mode) != AAC_OK) {
    std::fprintf(stderr, "channel mode %d refused\n", mode);
    return 1;
  }
  const int frame = aac_encoder_frame_size(enc);
  std::vector<float> pcm((size_t)frame * channels);
  std::vector<uint8_t> buf(1 << 20);
  for (;;) {
    const size_t got = std::fread(pcm.data(), sizeof(float) * channels, frame, in);
    if (got == 0) {
      break;
    }
    std::fill(pcm.begin() + (long)(got * channels), pcm.end(), 0.0f);
    const int n = aac_encoder_encode(enc, pcm.data(), frame, buf.data(), (int)buf.size());
    if (n < 0) {
      std::fprintf(stderr, "encode failed: %d\n", n);
      return 1;
    }
    std::fwrite(buf.data(), 1, n, out);
  }
  const int n = aac_encoder_flush(enc, buf.data(), (int)buf.size());
  if (n > 0) {
    std::fwrite(buf.data(), 1, n, out);
  }
  std::printf("%s: encoder delay %d\n", out_path, aac_encoder_delay(enc));
  aac_encoder_destroy(enc);
  std::fclose(in);
  std::fclose(out);
  return 0;
}

int loas_to_adts(const char* in_path, const char* out_path) {
  const std::vector<uint8_t> s = read_all(in_path);
  FILE* out = open_out(out_path);
  AacLatmConfig cfg = {};
  std::vector<uint8_t> au(16384);
  AacLatmPayload payloads[AAC_LATM_MAX_SUBFRAMES];
  size_t pos = 0;
  int units = 0;
  while (pos + AAC_LOAS_HEADER_BYTES <= s.size() && aac_loas_is_sync(s.data() + pos, (int)(s.size() - pos))) {
    const size_t len = AAC_LOAS_HEADER_BYTES + aac_loas_payload_length(s.data() + pos);
    const int n = aac_latm_read_mux_element(s.data() + pos + AAC_LOAS_HEADER_BYTES, (int)len - AAC_LOAS_HEADER_BYTES,
                                            1, &cfg, au.data(), (int)au.size(), payloads, AAC_LATM_MAX_SUBFRAMES,
                                            nullptr);
    if (n < 1 || cfg.num_layers != 1 || cfg.asc.aot != AAC_AOT_LC) {
      std::fprintf(stderr, "element %d cannot be carried in ADTS (%d)\n", units, n);
      return 1;
    }
    for (int k = 0; k < n; k++) {
      const int size = payloads[k].size + 7;
      const int rate_index = aac_asc_rate_index(cfg.asc.sample_rate);
      const int chan = cfg.asc.channel_config;
      const uint8_t header[7] = {
          0xFF,
          0xF1,  // MPEG-4, no CRC
          (uint8_t)(((AAC_AOT_LC - 1) << 6) | (rate_index << 2) | ((chan >> 2) & 1)),
          (uint8_t)(((chan & 3) << 6) | ((size >> 11) & 3)),
          (uint8_t)((size >> 3) & 0xFF),
          (uint8_t)(((size & 7) << 5) | 0x1F),
          0xFC,
      };
      std::fwrite(header, 1, sizeof(header), out);
      std::fwrite(au.data() + payloads[k].offset, 1, payloads[k].size, out);
      units++;
    }
    pos += len;
  }
  std::printf("%s: %d access units\n", out_path, units);
  std::fclose(out);
  return 0;
}

int decode(const char* in_path, const char* out_path, bool trim, bool drain) {
  const std::vector<uint8_t> s = read_all(in_path);
  FILE* out = open_out(out_path);
  AacDecoderHandle dec = aac_decoder_create(48000, 0);
  std::vector<float> pcm(AAC_DECODER_MAX_OUTPUT * 8);
  long written = 0;
  long trimmed = 0;
  int channels = 0;
  int delay = 0;
  size_t pos = 0;
  while (pos + 7 <= s.size() && s[pos] == 0xFF && (s[pos + 1] & 0xF6) == 0xF0) {
    const size_t len = ((s[pos + 3] & 3) << 11) | (s[pos + 4] << 3) | (s[pos + 5] >> 5);
    const int n = aac_decoder_decode(dec, s.data() + pos, (int)len, pcm.data(), (int)pcm.size());
    pos += len;
    if (n <= 0) {
      continue;
    }
    channels = aac_decoder_channels(dec);
    delay = aac_decoder_delay(dec);
    const int skip = trim ? (int)std::min<long>(n, std::max<long>(0, delay - trimmed)) : 0;
    trimmed += skip;
    std::fwrite(pcm.data() + (size_t)skip * channels, sizeof(float), (size_t)(n - skip) * channels, out);
    written += n - skip;
  }
  int tail = 0;
  if (drain) {
    tail = aac_decoder_flush(dec, pcm.data(), (int)pcm.size());
    if (tail > 0) {
      std::fwrite(pcm.data(), sizeof(float), (size_t)tail * channels, out);
      written += tail;
    }
  }
  std::printf("%s: %d channels, decoder delay %d, %ld trimmed, %d drained, %ld samples\n", out_path, channels, delay,
              trimmed, tail, written);
  aac_decoder_destroy(dec);
  std::fclose(out);
  return 0;
}

}  // namespace

int main(int argc, char** argv) {
  const std::string command = argc > 1 ? argv[1] : "";
  if (command == "encode" && argc == 6) {
    return encode(argv[2], argv[3], std::atoi(argv[4]), std::atoi(argv[5]));
  }
  if (command == "loas-to-adts" && argc == 4) {
    return loas_to_adts(argv[2], argv[3]);
  }
  if (command == "decode" && argc == 6) {
    return decode(argv[2], argv[3], std::atoi(argv[4]) != 0, std::atoi(argv[5]) != 0);
  }
  std::fprintf(stderr,
               "usage: %s encode IN.f32 OUT.aac CHANNELS MODE\n"
               "       %s loas-to-adts IN.loas OUT.aac\n"
               "       %s decode IN.aac OUT.f32 TRIM DRAIN\n",
               argv[0], argv[0], argv[0]);
  return 2;
}
