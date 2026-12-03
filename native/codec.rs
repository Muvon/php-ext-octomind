//! WebSocket client for event loops. Only the caller touches the network;
//! tungstenite retains the handshake, partial frames and control-frame state.
use crate::MAX_BYTES;
use ext_php_rs::{
    binary::Binary, boxed::ZBox, flags::ClassFlags, prelude::*, types::ZendHashTable,
};
use std::{
    collections::VecDeque,
    io::{self, Read, Write},
};
use tungstenite::{
    Error, HandshakeError, Message, WebSocket,
    client::IntoClientRequest,
    handshake::{MidHandshake, client::ClientHandshake},
    protocol::WebSocketConfig,
};

#[derive(Default, Debug)]
struct Buffers {
    incoming: VecDeque<u8>,
    outgoing: Vec<u8>,
}
impl Read for Buffers {
    fn read(&mut self, dst: &mut [u8]) -> io::Result<usize> {
        if self.incoming.is_empty() {
            Err(io::ErrorKind::WouldBlock.into())
        } else {
            self.incoming.read(dst)
        }
    }
}
impl Write for Buffers {
    fn write(&mut self, src: &[u8]) -> io::Result<usize> {
        self.outgoing.write(src)
    }
    fn flush(&mut self) -> io::Result<()> {
        Ok(())
    }
}

enum State {
    Upgrade(MidHandshake<ClientHandshake<Buffers>>),
    Open(WebSocket<Buffers>),
    Failed,
}

#[php_class]
#[php(name = "Octomind\\NativeCodec")]
#[php(flags = ClassFlags::Final.union(ClassFlags::NotSerializable))]
pub struct NativeCodec {
    state: State,
}

impl NativeCodec {
    fn buffers(&mut self) -> PhpResult<&mut Buffers> {
        match &mut self.state {
            State::Upgrade(h) => Ok(h.get_mut().get_mut()),
            State::Open(ws) => Ok(ws.get_mut()),
            State::Failed => Err("Connection is closed".into()),
        }
    }
    fn open(&mut self) -> PhpResult<&mut WebSocket<Buffers>> {
        match &mut self.state {
            State::Open(ws) => Ok(ws),
            _ => Err("WebSocket is not open".into()),
        }
    }
}

#[php_impl]
impl NativeCodec {
    pub fn __construct(url: &str) -> PhpResult<Self> {
        let request = url.into_client_request().map_err(|e| e.to_string())?;
        let config = WebSocketConfig::default()
            .max_message_size(Some(MAX_BYTES))
            .max_frame_size(Some(MAX_BYTES));
        let handshake = ClientHandshake::start(Buffers::default(), request, Some(config))
            .map_err(|e| e.to_string())?;
        Ok(Self {
            state: State::Upgrade(handshake),
        })
    }

    pub fn feed(&mut self, bytes: Binary<u8>) -> PhpResult<()> {
        let buffers = self.buffers()?;
        if buffers.incoming.len().saturating_add(bytes.len()) > MAX_BYTES + 14 {
            return Err("Undrained input exceeds the WebSocket buffer limit".into());
        }
        buffers.incoming.extend(Vec::from(bytes));
        Ok(())
    }

    pub fn drain(&mut self) -> PhpResult<Binary<u8>> {
        Ok(std::mem::take(&mut self.buffers()?.outgoing).into())
    }

    pub fn handshake(&mut self) -> PhpResult<bool> {
        if matches!(self.state, State::Open(_)) {
            return Ok(true);
        }
        let State::Upgrade(h) = std::mem::replace(&mut self.state, State::Failed) else {
            return Err("Handshake has failed".into());
        };
        match h.handshake() {
            Ok((ws, _)) => {
                self.state = State::Open(ws);
                Ok(true)
            }
            Err(HandshakeError::Interrupted(h)) => {
                self.state = State::Upgrade(h);
                Ok(false)
            }
            Err(e) => Err(e.to_string().into()),
        }
    }

    pub fn send(&mut self, bytes: Binary<u8>, binary: bool) -> PhpResult<()> {
        if bytes.len() > MAX_BYTES {
            return Err("Octomind frame exceeds 10 MiB".into());
        }
        let bytes = Vec::from(bytes);
        let msg = if binary {
            Message::binary(bytes)
        } else {
            Message::text(String::from_utf8(bytes).map_err(|_| "Invalid text message")?)
        };
        self.open()?.send(msg).map_err(|e| e.to_string().into())
    }

    /// [opcode, payload], or null for incomplete input (never EOF).
    pub fn receive(&mut self) -> PhpResult<Option<ZBox<ZendHashTable>>> {
        let ws = self.open()?;
        let (opcode, bytes) = match ws.read() {
            Ok(Message::Text(s)) => (1, s.as_bytes().to_vec()),
            Ok(Message::Binary(b)) => (2, b.to_vec()),
            Ok(msg @ (Message::Ping(_) | Message::Pong(_) | Message::Close(_))) => {
                let opcode = match msg {
                    Message::Ping(_) => 9,
                    Message::Pong(_) => 10,
                    _ => 8,
                };
                ws.flush().map_err(|e| e.to_string())?;
                (opcode, msg.into_data().to_vec())
            }
            Err(Error::Io(e)) if e.kind() == io::ErrorKind::WouldBlock => return Ok(None),
            Err(e) => return Err(e.to_string().into()),
            Ok(Message::Frame(_)) => return Err("Unexpected raw frame".into()),
        };
        let mut frame = ZendHashTable::new();
        frame.push(opcode).map_err(|e| e.to_string())?;
        frame.push(Binary::new(bytes)).map_err(|e| e.to_string())?;
        Ok(Some(frame))
    }
}
