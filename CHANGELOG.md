# Changelog

## [0.1.1] - 2026-12-03

Added an event-loop-friendly WebSocket codec and a PHP WebSocket client with native transport.

### ✨ New Features & Enhancements

- **codec**: add event-loop-friendly websocket codec `b22f153a`
- **client**: provide PHP WebSocket client and native transport `cfb6acaf`

### 🔧 Improvements & Optimizations

- **release**: publish tested extensions from version tags `9c83216f`
- **github-actions**: pin Linux checks to Ubuntu 26.04 and LLVM 21 `25edeece`

### 📚 Documentation & Examples

- **readme**: rework project setup and API documentation `acb9fe27`
- **readme**: clarify setup and usage guidance `143ebcbe`
- **docs**: document websocket usage and compatibility `7877107f`

## [0.1.1]

- Add `Octomind\NativeCodec` for event-loop clients that manage their own WebSocket I/O.
- Provide a prebuilt PHP 8.6 extension for Ubuntu 26.04 x86-64 alongside the tagged PHP client source.
