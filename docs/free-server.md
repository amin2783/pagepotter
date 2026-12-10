# A free server

pagepotter needs a computer that is always on and runs Ubuntu 24.04 or 26.04, or Debian 12 or 13, and a name that leads visitors to it. Three ways to get both without paying:

- **Oracle Cloud's Always Free VMs**: the most room for nothing. Signing up needs a card (to check you're a person; Always Free things aren't charged) and can be picky.
- **Google Cloud's free e2-micro**: one small VM, quick to make from the browser. Signing up needs a card too.
- **A computer you already have**, such as an old laptop, a mini PC or a Raspberry Pi, with **Tailscale Funnel**. It needs no public address, so it works behind a home router.

The first two get their name from DuckDNS; the third gets one from Tailscale.

## Oracle Cloud

1. Sign up at [oracle.com/cloud/free](https://www.oracle.com/cloud/free/). Pick the home region carefully: it can't be changed later, and Always Free VMs are only made there.
2. **Compute → Instances → Create instance.** Image: Canonical Ubuntu 24.04. Shape: `VM.Standard.E2.1.Micro` (1 GB of memory, usually available), or `VM.Standard.A1.Flex` with 1 OCPU and 6 GB if your region has room for it (it often says "out of capacity"). Leave "Assign a public IPv4 address" on, and add your SSH key or save the one Oracle makes.
3. Open ports 80 and 443 in Oracle's network: on the instance's page, open its subnet, then its **Security List → Add Ingress Rules**: source `0.0.0.0/0`, IP protocol TCP, destination port range `80,443`.
4. Open them on the VM too. Oracle's Ubuntu lets in only SSH, so log in (`ssh ubuntu@<public address>`) and run:

   ```bash
   sudo iptables -I INPUT 6 -m state --state NEW -p tcp --dport 80 -j ACCEPT
   sudo iptables -I INPUT 6 -m state --state NEW -p tcp --dport 443 -j ACCEPT
   sudo netfilter-persistent save
   ```

   The new rules have to come before the one that turns everything else away; `sudo iptables -L INPUT --line-numbers` shows where that is if 6 isn't right.

## Google Cloud

Google lists one `e2-micro` VM in Oregon, Iowa or South Carolina, 30 GB of *standard* disk and 1 GB of outgoing traffic a month as free ([the details](https://cloud.google.com/free/docs/free-cloud-features#compute)). The console's default disk type is not the free one, so these commands set it. Open the [Cloud Shell](https://shell.cloud.google.com) (a terminal in the browser) and run:

```bash
gcloud compute firewall-rules create pagepotter-web --allow=tcp:80,tcp:443 --target-tags=pagepotter
gcloud compute instances create pagepotter --zone=us-central1-a --machine-type=e2-micro \
    --image-family=ubuntu-2404-lts-amd64 --image-project=ubuntu-os-cloud \
    --boot-disk-type=pd-standard --boot-disk-size=30GB --tags=pagepotter
gcloud compute ssh pagepotter --zone=us-central1-a
```

If gcloud asks to enable the Compute Engine API, answer y. The second command prints the VM's address under `EXTERNAL_IP`. After a few days, look at **Billing → Reports**: Google changes the free tier now and then, and the public IP address and the disk type are where surprise charges come from. If the VM is stopped and started again, its address can change; update it at DuckDNS then.

## A name from DuckDNS

1. Log in at [duckdns.org](https://www.duckdns.org) and add a name, say `myname`.
2. Put the server's public address in its **current ip** box and press **update ip**.

That's all: DuckDNS also answers `edit.myname.duckdns.org`, where setup puts the editor.

## Install pagepotter

On the server:

```bash
sudo apt-get install -y git
sudo git clone https://github.com/amin2783/pagepotter.git /opt/pagepotter
sudo bash /opt/pagepotter/setup.sh
```

Answer the first question with `myname.duckdns.org`, pick a username and password for the editor, and press Enter for the rest. [setup.md](setup.md) explains each question.

## A computer at home, with Tailscale Funnel

Most home internet connections have no address of their own for a computer behind the router, so visitors can't reach it directly. [Tailscale Funnel](https://tailscale.com/kb/1223/funnel) brings them in through Tailscale's servers instead, with a name and a certificate from Tailscale. The free Personal plan includes it. The computer has to stay on, and run Ubuntu or Debian (Raspberry Pi OS is Debian).

1. Make a free account at [tailscale.com](https://login.tailscale.com/start).
2. Install Tailscale and log the computer in. On Ubuntu 24.04:

   ```bash
   curl -fsSL https://pkgs.tailscale.com/stable/ubuntu/noble.noarmor.gpg | sudo tee /usr/share/keyrings/tailscale-archive-keyring.gpg >/dev/null
   curl -fsSL https://pkgs.tailscale.com/stable/ubuntu/noble.tailscale-keyring.list | sudo tee /etc/apt/sources.list.d/tailscale.list
   sudo apt-get update && sudo apt-get install -y tailscale
   sudo tailscale up
   ```

   For Debian and Raspberry Pi OS, [tailscale.com/download/linux](https://tailscale.com/download/linux) has the same lines for your system.
3. In Tailscale's admin console, on the **DNS** page, turn on **MagicDNS** and **HTTPS Certificates**.
4. Install pagepotter as above. Setup shows the computer's Tailscale name (`machine.tailnet.ts.net`): answer the first question with it.

The site is then at `https://machine.tailnet.ts.net` and the editor at `https://machine.tailnet.ts.net:8443`. If Funnel isn't allowed for the computer yet, setup shows Tailscale's link to allow it and waits. The very first visit can take a few seconds while Tailscale gets the certificate, and a new name can take a few minutes to work everywhere.

Good to know:

- Everything goes through Tailscale's servers, which limit the speed. That's plenty for a learner's site.
- `sudo pagepotter uninstall` switches Funnel off again.
- This way hasn't been tried on a real Funnel yet. If something doesn't work, please [open an issue](https://github.com/amin2783/pagepotter/issues).
