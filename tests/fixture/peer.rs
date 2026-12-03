//! Scripted peer for PHP integration tests; no provider, server account or test crate.
use std::net::TcpListener;
use std::time::Duration;
use tungstenite::protocol::frame::{
    Frame,
    coding::{Data, OpCode},
};
use tungstenite::{Message, accept};

fn main() {
    let listener = TcpListener::bind("127.0.0.1:0").unwrap();
    println!("ws://{}", listener.local_addr().unwrap());
    let accept_peer = || {
        let (stream, _) = listener.accept().unwrap();
        stream
            .set_read_timeout(Some(Duration::from_secs(10)))
            .unwrap();
        accept(stream).unwrap()
    };

    let mut ws = accept_peer();
    // The first JSON message is fragmented around a transport heartbeat.
    let mut events = include_str!("../events.jsonl").lines();
    let (start, end) = events.next().unwrap().split_at(1);
    ws.send(Message::Frame(Frame::message(
        start,
        OpCode::Data(Data::Text),
        false,
    )))
    .unwrap();
    ws.send(Message::Ping(b"heartbeat".to_vec().into()))
        .unwrap();
    assert_eq!(
        ws.read().unwrap(),
        Message::Pong(b"heartbeat".to_vec().into())
    );
    ws.send(Message::Frame(Frame::message(
        end,
        OpCode::Data(Data::Continue),
        true,
    )))
    .unwrap();
    for event in events {
        ws.send(Message::text(event)).unwrap();
    }
    for expected in include_str!("../requests.jsonl").lines() {
        assert_eq!(ws.read().unwrap().into_text().unwrap().as_str(), expected);
    }
    ws.send(Message::text("{")).unwrap();
    ws.send(Message::text(r#"{"type":2}"#)).unwrap();
    ws.send(Message::text("[]")).unwrap();
    ws.close(None).unwrap();
    assert!(matches!(ws.read().unwrap(), Message::Close(_)));

    let mut ws = accept_peer();
    ws.send(Message::Binary(vec![1].into())).unwrap();
    let mut ws = accept_peer();
    ws.send(Message::text("x".repeat(10 * 1024 * 1024 + 1)))
        .unwrap_or_else(|e| {
            // A client may drop the socket as soon as it sees the oversize frame header.
            assert!(matches!(e, tungstenite::Error::Io(_)));
        });
    let mut ws = accept_peer();
    assert!(matches!(ws.read().unwrap(), Message::Close(_)));
}
