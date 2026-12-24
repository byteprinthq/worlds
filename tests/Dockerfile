# The image for the pretended server of tests/server.py: like the usual ones it runs the start command of the panel.
# docker build -t byteprint-worlds-test:1 tests
FROM byteprint-game:1
CMD ["bash", "-c", "eval \"exec $(echo \"$STARTUP\" | sed -e 's/{{/${/g' -e 's/}}/}/g')\""]
