//! Blocking text transport. The Composer layer owns the Octomind JSON protocol.
mod codec;
use ext_php_rs::{flags::ClassFlags, prelude::*};
use std::net::{TcpStream, ToSocketAddrs};
use std::time::Duration;
use tungstenite::client::{IntoClientRequest, uri_mode};
use tungstenite::http::header::AUTHORIZATION;
use tungstenite::protocol::WebSocketConfig;
use tungstenite::stream::{MaybeTlsStream, Mode};
use tungstenite::{Message, WebSocket, client_tls_with_config};

const MAX_BYTES: usize = 10 * 1024 * 1024;
type Socket = WebSocket<MaybeTlsStream<TcpStream>>;

#[php_class]
#[php(name = "Octomind\\NativeSocket")]
#[php(flags = ClassFlags::Final.union(ClassFlags::NotSerializable))]
pub struct NativeSocket {
    socket: Option<Socket>,
}

#[php_impl]
impl NativeSocket {
    #[php(sensitive(token))]
    pub fn connect(url: &str, timeout: i64, token: Option<&str>) -> PhpResult<Self> {
        if timeout <= 0 {
            return Err("Timeout must be positive (seconds)".into());
        }
        let mut request = url
            .into_client_request()
            .map_err(|_| "Invalid WebSocket URL")?;
        let uri = request.uri();
        let mode = uri_mode(uri).map_err(|_| "Expected a ws:// or wss:// URL")?;
        let host = uri
            .host()
            .ok_or("Missing WebSocket host")?
            .trim_start_matches('[')
            .trim_end_matches(']');
        let port = uri.port_u16().unwrap_or(match mode {
            Mode::Plain => 80,
            Mode::Tls => 443,
        });
        let timeout = Duration::from_secs(timeout as u64);
        let mut addrs = (host, port).to_socket_addrs().map_err(|e| e.to_string())?;
        let tcp = addrs
            .find_map(|addr| TcpStream::connect_timeout(&addr, timeout).ok())
            .ok_or("Could not connect to WebSocket host")?;
        tcp.set_nodelay(true).map_err(|e| e.to_string())?;
        tcp.set_read_timeout(Some(timeout))
            .map_err(|e| e.to_string())?;
        tcp.set_write_timeout(Some(timeout))
            .map_err(|e| e.to_string())?;
        if let Some(token) = token {
            let value = format!("Bearer {token}")
                .parse()
                .map_err(|_| "Invalid bearer token")?;
            request.headers_mut().insert(AUTHORIZATION, value);
        }
        let config = WebSocketConfig::default()
            .max_message_size(Some(MAX_BYTES))
            .max_frame_size(Some(MAX_BYTES));
        let (socket, _) = client_tls_with_config(request, tcp, Some(config), None)
            .map_err(|e| format!("WebSocket handshake failed: {e}"))?;
        Ok(Self {
            socket: Some(socket),
        })
    }

    pub fn send(&mut self, text: String) -> PhpResult<()> {
        if text.len() > MAX_BYTES {
            return Err("Octomind frame exceeds 10 MiB".into());
        }
        let socket = self.socket.as_mut().ok_or("Socket is closed")?;
        if let Err(e) = socket.send(Message::text(text)) {
            self.socket = None;
            return Err(e.to_string().into());
        }
        Ok(())
    }

    pub fn receive(&mut self) -> PhpResult<Option<String>> {
        let Some(socket) = self.socket.as_mut() else {
            return Ok(None);
        };
        loop {
            let result = match socket.read() {
                Ok(Message::Text(text)) => return Ok(Some(text.to_string())),
                Ok(Message::Ping(_)) => socket.flush(), // flush tungstenite's queued pong
                Ok(Message::Pong(_)) => continue,
                Ok(Message::Close(_)) => {
                    let result = socket.flush();
                    self.socket = None;
                    result.map_err(|e| e.to_string())?;
                    return Ok(None);
                }
                Ok(_) => {
                    self.socket = None;
                    return Err("Expected a WebSocket text message".into());
                }
                Err(e) => Err(e),
            };
            if let Err(e) = result {
                self.socket = None;
                return Err(e.to_string().into());
            }
        }
    }

    pub fn disconnect(&mut self) -> PhpResult<()> {
        if let Some(mut socket) = self.socket.take() {
            socket.close(None).map_err(|e| e.to_string())?;
        }
        Ok(())
    }
}

#[php_module]
pub fn get_module(module: ModuleBuilder) -> ModuleBuilder {
    module.class::<NativeSocket>().class::<codec::NativeCodec>()
}
