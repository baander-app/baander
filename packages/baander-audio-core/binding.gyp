{
  "targets": [
    {
      "target_name": "baander_audio_core",
      "sources": [
        "node/src/addon.cc",
        "node/src/flac_addon.cc",
        "src/tables.cpp",
        "src/aac_cpu.cpp",
        "src/dsp.cpp",
        "src/fft.cpp",
        "src/mdct.cpp",
        "src/lowdelay.cpp",
        "src/eld_tables.cpp",
        "src/ics.cpp",
        "src/bitstream.cpp",
        "src/channel_map.cpp",
        "src/qmf.cpp",
        "src/sbr_tables.cpp",
        "src/sbr_freq.cpp",
        "src/ps_hybrid.cpp",
        "src/asc.cpp",
        "src/latm.cpp",
        "src/transport.cpp",
        "src/drc.cpp",
        "src/unidrc_parse.cpp",
        "src/unidrc_gain.cpp",
        "src/unidrc.cpp",
        "src/api.cpp",
        "src/decoder.cpp",
        "src/decoder_output.cpp",
        "src/limiter.cpp",
        "src/conceal.cpp",
        "src/er_vcb11.cpp",
        "src/er_rvlc.cpp",
        "src/er_hcr.cpp",
        "src/usac_lpd.cpp",
        "src/usac_lpc.cpp",
        "src/usac_acelp.cpp",
        "src/usac_tcx.cpp",
        "src/usac_fac.cpp",
        "src/usac_lpd_tables.cpp",
        "src/sbr_dec.cpp",
        "src/sbr_esbr.cpp",
        "src/ps_dec.cpp",
        "src/mps212.cpp",
        "src/mps_params.cpp",
        "src/mps_config.cpp",
        "src/mps_frame.cpp",
        "src/mps_glue.cpp",
        "src/mps_ld.cpp",
        "src/mps_ld_tables.cpp",
        "src/mps212_tables.cpp",
        "src/mps_tables.cpp",
        "src/mps_tree.cpp",
        "src/mps_dec.cpp",
        "src/psycho.cpp",
        "src/encoder_tools.cpp",
        "src/afterburner.cpp",
        "src/encoder.cpp",
        "src/sbr_enc.cpp",
        "src/ps_enc.cpp",
        "src/qmf_ld.cpp",
        "src/sbr_ld.cpp",
        "src/sbr_ld_enc.cpp",
        "src/usac_config.cpp",
        "src/usac_frame.cpp",
        "src/usac_arith_tables.cpp",
        "src/usac_arith.cpp",
        "src/usac_stereo.cpp",
        "src/loudness.cpp",
        "src/usac_fd.cpp",
        "src/usac_enc_config.cpp",
        "src/usac_arith_enc.cpp",
        "src/usac_enc.cpp",
        "src/sbr_enc_usac.cpp",
        "src/mps212_enc.cpp",
        "src/drc_gen.cpp",
        "src/flac_format.cpp",
        "src/flac_dec.cpp",
        "src/flac_api.cpp",
        "src/flac_enc.cpp",
        "src/flac_lpc.cpp",
        "src/flac_dsp.cpp",
        "src/flac_meta.cpp"
      ],
      "include_dirs": [
        "<!@(node -p \"require('node-addon-api').include\")",
        "include"
      ],
      "defines": [
        "NAPI_DISABLE_CPP_EXCEPTIONS",
        "NAPI_VERSION=8",
        "BAC_AAC_HAVE_ENCODER",
        "BAC_AAC_HAVE_DECODER"
      ],
      "cflags_cc": ["-std=c++26", "-O3", "-fvisibility=hidden", "-ffp-contract=off"],
      "cflags_cc!": ["-fno-exceptions", "-fno-rtti"],
      "xcode_settings": {
        "CLANG_CXX_LANGUAGE_STANDARD": "c++26",
        "GCC_ENABLE_CPP_EXCEPTIONS": "YES",
        "MACOSX_DEPLOYMENT_TARGET": "11.0",
        "OTHER_CFLAGS": ["-O3", "-ffp-contract=off"]
      },
      "msvs_settings": {
        "VCCLCompilerTool": {
          "ExceptionHandling": 1,
          "AdditionalOptions": ["/std:c++latest", "/O2"]
        }
      },
      "conditions": [
        ["OS=='win'", {"defines": ["_USE_MATH_DEFINES", "NOMINMAX"]}],
        ["target_arch=='x64' or target_arch=='ia32'", {
          "sources": ["src/simd/sse2.cpp", "src/simd/flac_sse2.cpp"],
          "defines": ["BAC_AAC_SSE2"],
          "cflags_cc": ["-msse2"]
        }],
        ["target_arch=='ia32'", {
          "cflags_cc": ["-mfpmath=sse"]
        }],
        ["target_arch=='arm64'", {
          "sources": ["src/simd/neon.cpp", "src/simd/flac_neon.cpp"],
          "defines": ["BAC_AAC_NEON"]
        }]
      ]
    }
  ]
}
