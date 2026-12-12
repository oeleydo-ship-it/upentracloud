{{-- Docker Engine and the compose plugin from Docker's apt repository, for provisioning and for "Install Docker" on a server without it. Runs as root. --}}
docker_apt="apt-get -o DPkg::Lock::Timeout=300 -y -q"
if ! command -v docker >/dev/null 2>&1; then
    install -m 0755 -d /etc/apt/keyrings
    curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
    chmod a+r /etc/apt/keyrings/docker.asc
    echo "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu $(. /etc/os-release && echo "$VERSION_CODENAME") stable" \
        > /etc/apt/sources.list.d/docker.list
    DEBIAN_FRONTEND=noninteractive $docker_apt update
fi
DEBIAN_FRONTEND=noninteractive $docker_apt install docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
systemctl enable --now docker
{{-- The deploy user runs docker build and docker run for Docker, Go and Rust apps. --}}
if id -u upentra >/dev/null 2>&1; then
    usermod -aG docker upentra
fi
